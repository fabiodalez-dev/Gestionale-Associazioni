<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Settings\WalletSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Tessera in Google Wallet (link con JWT firmato) e Apple Wallet (file
 * .pkpass firmato). Il codice QR è quello di verifica della tessera, quindi
 * lo scanner lo riconosce come quello stampato.
 */
class TesseraWallet
{
    private const COLORE = [13, 148, 136];

    public function __construct(private readonly TesseraQrService $qr) {}

    /** Link "Aggiungi a Google Wallet", null se non configurato. */
    public function linkGoogle(Tessera $tessera): ?string
    {
        $associazione = $this->associazione($tessera);
        $impostazioni = $associazione->impostazioni(WalletSettings::class);
        $credenziali = $impostazioni->googleCredenziali();
        if (! $impostazioni->google() || $credenziali === null) {
            return null;
        }

        // Google consiglia link sotto i 1800 caratteri: nomi troncati e niente dati ripetuti
        $testo = fn (string $valore) => ['defaultValue' => ['language' => 'it', 'value' => $valore]];
        $classe = $impostazioni->google_emittente.'.tessera_'.str_replace('-', '', $associazione->id);
        $oggetto = [
            // La scadenza nell'id: una tessera prorogata diventa un nuovo pass
            'id' => $impostazioni->google_emittente.'.'.str_replace('-', '', $tessera->id).'_'.$tessera->data_scadenza->format('Ymd'),
            'classId' => $classe,
            'state' => 'ACTIVE',
            'cardTitle' => $testo(mb_strimwidth($associazione->nome, 0, 40, '…')),
            'header' => $testo(mb_strimwidth((string) $tessera->socio?->nome_completo, 0, 40, '…')),
            'subheader' => $testo('Socio'),
            'hexBackgroundColor' => vsprintf('#%02x%02x%02x', self::COLORE),
            'barcode' => ['type' => 'QR_CODE', 'value' => $this->qr->verificationUrl($tessera)],
            'validTimeInterval' => ['end' => ['date' => $tessera->data_scadenza->copy()->endOfDay()->toIso8601String()]],
            'textModulesData' => [
                ['id' => 'numero', 'header' => 'Tessera', 'body' => $tessera->numero_tessera],
                ['id' => 'scade', 'header' => 'Valida fino al', 'body' => $tessera->data_scadenza->format('d/m/Y')],
            ],
        ];
        $jwt = self::jwt([
            'iss' => $credenziali['client_email'],
            'aud' => 'google',
            'typ' => 'savetowallet',
            'iat' => now()->getTimestamp(),
            'payload' => ['genericClasses' => [['id' => $classe]], 'genericObjects' => [$oggetto]],
        ], $credenziali['private_key']);

        return $jwt === null ? null : 'https://pay.google.com/gp/v/save/'.$jwt;
    }

    /** Contenuto del file .pkpass, null se non configurato. */
    public function passApple(Tessera $tessera): ?string
    {
        $associazione = $this->associazione($tessera);
        $impostazioni = $associazione->impostazioni(WalletSettings::class);
        $chiavi = $impostazioni->appleChiavi();
        if (! $impostazioni->apple() || $chiavi === null) {
            return null;
        }

        $barcode = ['format' => 'PKBarcodeFormatQR', 'message' => $this->qr->verificationUrl($tessera), 'messageEncoding' => 'iso-8859-1', 'altText' => $tessera->numero_tessera];
        $file = [
            'pass.json' => json_encode([
                'formatVersion' => 1,
                'passTypeIdentifier' => $impostazioni->apple_pass,
                'teamIdentifier' => $impostazioni->apple_team,
                'serialNumber' => $tessera->id,
                'organizationName' => $associazione->nome,
                'description' => 'Tessera di '.$associazione->nome,
                'logoText' => $associazione->nome,
                'backgroundColor' => 'rgb('.implode(', ', self::COLORE).')',
                'foregroundColor' => 'rgb(255, 255, 255)',
                'labelColor' => 'rgb(255, 255, 255)',
                'expirationDate' => $tessera->data_scadenza->copy()->endOfDay()->toIso8601String(),
                'barcodes' => [$barcode],
                'generic' => [
                    'primaryFields' => [['key' => 'socio', 'label' => 'Socio', 'value' => (string) $tessera->socio?->nome_completo]],
                    'secondaryFields' => [
                        ['key' => 'numero', 'label' => 'Tessera', 'value' => $tessera->numero_tessera],
                        ['key' => 'scade', 'label' => 'Valida fino al', 'value' => $tessera->data_scadenza->format('d/m/Y')],
                    ],
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
        foreach (['icon.png' => 29, 'icon@2x.png' => 58, 'icon@3x.png' => 87] as $nome => $lato) {
            $file[$nome] = self::icona($lato);
        }
        // Il formato di Apple prevede SHA-1 per il manifest
        $file['manifest.json'] = json_encode(array_map(sha1(...), $file), JSON_THROW_ON_ERROR);

        $cartella = storage_path('app/private/tmp/wallet-'.Str::random(20));
        File::ensureDirectoryExists($cartella, 0700);
        try {
            $file['signature'] = self::firma($file['manifest.json'], $chiavi, $cartella);
            $zip = new ZipArchive;
            if ($zip->open($cartella.'/pass.zip', ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Impossibile creare il file della tessera.');
            }
            foreach ($file as $nome => $contenuto) {
                $zip->addFromString($nome, $contenuto);
            }
            $zip->close();

            return File::get($cartella.'/pass.zip');
        } finally {
            File::deleteDirectory($cartella);
        }
    }

    /**
     * Legge il .p12 esportato dal Mac e il certificato intermedio di Apple.
     *
     * @return array{apple_chiavi_cifrate: string, apple_pass: string, apple_team: string, apple_scade_il: string}
     *
     * @throws \InvalidArgumentException
     */
    public static function leggiCertificatoApple(string $p12, string $password, string $intermedio): array
    {
        $chiavi = [];
        if (! openssl_pkcs12_read($p12, $chiavi, $password)) {
            throw new \InvalidArgumentException('File .p12 o password non validi. Se la password è giusta, il file usa una cifratura vecchia: esportalo di nuovo con "openssl pkcs12 -legacy".');
        }
        if (! str_contains($intermedio, '-----BEGIN')) {
            $intermedio = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($intermedio), 64, "\n")."-----END CERTIFICATE-----\n";
        }
        $dati = openssl_x509_parse($chiavi['cert']) ?: [];
        $pass = $dati['subject']['UID'] ?? null;
        $team = $dati['subject']['OU'] ?? null;
        if (! is_string($pass) || ! str_starts_with($pass, 'pass.') || ! is_string($team)) {
            throw new \InvalidArgumentException('Il certificato non è di tipo Pass Type ID.');
        }
        $pubblica = openssl_pkey_get_public($intermedio);
        if ($pubblica === false || openssl_x509_verify($chiavi['cert'], $pubblica) !== 1) {
            throw new \InvalidArgumentException('Il certificato intermedio non è quello che ha firmato il tuo certificato: scarica da Apple la versione indicata nel certificato (di solito WWDR G4).');
        }

        return [
            'apple_chiavi_cifrate' => Crypt::encryptString((string) json_encode(['certificato' => $chiavi['cert'], 'chiave' => $chiavi['pkey'], 'intermedio' => $intermedio])),
            'apple_pass' => $pass,
            'apple_team' => $team,
            'apple_scade_il' => gmdate('Y-m-d', (int) $dati['validTo_time_t']),
        ];
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    private static function jwt(array $dati, string $chiave): ?string
    {
        $base64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $testo = $base64('{"alg":"RS256","typ":"JWT"}').'.'.$base64(json_encode($dati, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $privata = openssl_pkey_get_private($chiave);
        $firma = '';

        return $privata !== false && openssl_sign($testo, $firma, $privata, OPENSSL_ALGO_SHA256) ? $testo.'.'.$base64($firma) : null;
    }

    /**
     * @param  array{certificato: string, chiave: string, intermedio: string}  $chiavi
     */
    private static function firma(string $manifest, array $chiavi, string $cartella): string
    {
        File::put($cartella.'/manifest.json', $manifest);
        File::put($cartella.'/intermedio.pem', $chiavi['intermedio']);
        if (! openssl_cms_sign($cartella.'/manifest.json', $cartella.'/signature', $chiavi['certificato'], $chiavi['chiave'], [], OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, OPENSSL_ENCODING_DER, $cartella.'/intermedio.pem')) {
            throw new RuntimeException('Firma della tessera non riuscita: '.openssl_error_string());
        }

        return File::get($cartella.'/signature');
    }

    private static function icona(int $lato): string
    {
        $originale = imagecreatefrompng(public_path('assets/icons/icon-192.png'));
        $piccola = $originale === false ? false : imagescale($originale, $lato, $lato);
        if ($piccola === false) {
            throw new RuntimeException('Icona della tessera non leggibile.');
        }
        imagesavealpha($piccola, true);
        ob_start();
        imagepng($piccola);

        return (string) ob_get_clean();
    }

    private function associazione(Tessera $tessera): Associazione
    {
        return $tessera->associazione ?? throw new RuntimeException('Tessera senza associazione.');
    }
}
