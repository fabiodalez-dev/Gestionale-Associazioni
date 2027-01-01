<?php

namespace App\Services\Comunicazione;

use App\Jobs\InviaNotificaPush;
use App\Models\IscrizionePush;
use App\Models\Socio;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Notifiche push ai telefoni dei soci: Web Push con cifratura aes128gcm (RFC
 * 8291) e chiavi VAPID (RFC 8292), senza servizi intermedi. La chiave VAPID
 * deriva da APP_KEY: se cambia, i soci riattivano le notifiche.
 */
class NotifichePush
{
    /**
     * Servizi push dei browser. L'indirizzo arriva dal dispositivo: senza
     * questo elenco il server chiamerebbe qualunque indirizzo.
     */
    private const SERVIZI = ['fcm.googleapis.com', 'web.push.apple.com', '.push.apple.com', '.push.services.mozilla.com', '.notify.windows.com'];

    /** Intestazione DER di una chiave pubblica P-256, seguita dal punto non compresso. */
    private const DER_PUBBLICA = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function ammesso(string $endpoint): bool
    {
        $url = parse_url($endpoint);
        if (($url['scheme'] ?? '') !== 'https' || isset($url['port']) || isset($url['user'])) {
            return false;
        }
        foreach (self::SERVIZI as $servizio) {
            if ($servizio[0] === '.' ? str_ends_with($url['host'] ?? '', $servizio) : ($url['host'] ?? '') === $servizio) {
                return true;
            }
        }

        return false;
    }

    /** Accoda la notifica per ogni dispositivo del socio, se può ancora entrare nell'area soci. */
    public function accoda(Socio $socio, string $testo): void
    {
        if (! $socio->puoAccedereAreaSoci()) {
            return;
        }
        IscrizionePush::allTenants()->where('socio_id', $socio->id)->pluck('id')
            ->each(fn (string $id) => InviaNotificaPush::dispatch($id, (string) $socio->associazione?->nome, $testo));
    }

    public function invia(IscrizionePush $iscrizione, string $titolo, string $testo): void
    {
        if (! self::ammesso($iscrizione->endpoint)) {
            $iscrizione->delete();

            return;
        }

        $locale = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC])
            ?: throw new RuntimeException('OpenSSL non genera chiavi P-256.');
        $corpo = self::cifra(
            json_encode(['titolo' => $titolo, 'testo' => $testo, 'url' => route('area-soci.dashboard')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            self::daBase64($iscrizione->p256dh),
            self::daBase64($iscrizione->auth),
            random_bytes(16),
            $locale,
        );

        $risposta = Http::withHeaders([
            'Authorization' => 'vapid t='.$this->jwt($iscrizione->endpoint).', k='.$this->chiavePubblica(),
            'Content-Encoding' => 'aes128gcm',
            'TTL' => '86400',
        ])->withBody($corpo, 'application/octet-stream')->withoutRedirecting()->timeout(10)->post($iscrizione->endpoint);

        // Dispositivo che ha tolto il permesso o disinstallato l'app
        if (in_array($risposta->status(), [404, 410], true)) {
            $iscrizione->delete();

            return;
        }
        $risposta->throw();
    }

    public function chiavePubblica(): string
    {
        return self::inBase64(self::punto($this->vapid()));
    }

    /** RFC 8291: un solo record, con sale e chiave pubblica nell'intestazione. */
    public static function cifra(string $testo, string $pubblicaDispositivo, string $auth, string $sale, OpenSSLAsymmetricKey $locale): string
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::DER_PUBBLICA).$pubblicaDispositivo), 64, "\n")."-----END PUBLIC KEY-----\n";
        $dispositivo = strlen($pubblicaDispositivo) === 65 ? openssl_pkey_get_public($pem) : false;
        $segreto = $dispositivo === false ? false : openssl_pkey_derive($dispositivo, $locale);
        if ($segreto === false) {
            throw new RuntimeException('Chiave del dispositivo non valida.');
        }
        $pubblicaLocale = self::punto($locale);
        $ikm = hash_hkdf('sha256', $segreto, 32, "WebPush: info\0".$pubblicaDispositivo.$pubblicaLocale, $auth);
        $chiave = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sale);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sale);
        $tag = '';
        // Il byte 2 chiude l'ultimo record
        $cifrato = openssl_encrypt($testo."\x02", 'aes-128-gcm', $chiave, OPENSSL_RAW_DATA, $nonce, $tag);

        return $sale.pack('N', 4096).chr(strlen($pubblicaLocale)).$pubblicaLocale.$cifrato.$tag;
    }

    public static function daBase64(string $valore): string
    {
        return (string) base64_decode(strtr($valore, '-_', '+/'));
    }

    /** Chiave privata P-256 dai suoi 32 byte: OpenSSL ne ricava la pubblica. */
    public static function privata(string $byte): OpenSSLAsymmetricKey
    {
        $der = hex2bin('30310201010420').$byte.hex2bin('a00a06082a8648ce3d030107');

        return openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n")
            ?: throw new RuntimeException('Chiave P-256 non valida.');
    }

    private static function inBase64(string $valore): string
    {
        return rtrim(strtr(base64_encode($valore), '+/', '-_'), '=');
    }

    /** Punto non compresso (65 byte) della chiave pubblica. */
    private static function punto(OpenSSLAsymmetricKey $chiave): string
    {
        $ec = openssl_pkey_get_details($chiave)['ec'] ?? throw new RuntimeException('Chiave EC non leggibile.');

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private function vapid(): OpenSSLAsymmetricKey
    {
        return self::privata(hash_hkdf('sha256', (string) config('app.key'), 32, 'notifiche-push-vapid'));
    }

    private function jwt(string $endpoint): string
    {
        $testo = self::inBase64('{"typ":"JWT","alg":"ES256"}').'.'.self::inBase64(json_encode([
            'aud' => 'https://'.parse_url($endpoint, PHP_URL_HOST),
            'exp' => now()->addHours(12)->getTimestamp(),
            'sub' => (string) config('app.url'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $der = '';
        openssl_sign($testo, $der, $this->vapid(), OPENSSL_ALGO_SHA256);

        // Da DER (due interi) ai 64 byte richiesti dai JWT
        $posizione = 2;
        $firma = '';
        for ($i = 0; $i < 2; $i++) {
            $lunghezza = ord($der[$posizione + 1]);
            $firma .= str_pad(ltrim(substr($der, $posizione + 2, $lunghezza), "\0"), 32, "\0", STR_PAD_LEFT);
            $posizione += 2 + $lunghezza;
        }

        return $testo.'.'.self::inBase64($firma);
    }
}
