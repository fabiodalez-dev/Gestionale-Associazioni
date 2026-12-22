<?php

namespace App\Services\Pagamenti\Gateways;

use App\Models\PagamentoSatispay;
use App\Models\PaymentGatewaySetting;
use App\Services\Pagamenti\Pagabile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * API Business di Satispay. Ogni richiesta è firmata con la chiave privata
 * dell'associazione; la chiave pubblica si registra una volta sola con il
 * codice di attivazione preso dalla dashboard di Satispay.
 */
class SatispayGateway
{
    private const HOST = [
        'live' => 'authservices.satispay.com',
        'sandbox' => 'staging.authservices.satispay.com',
    ];

    /**
     * Registra una nuova coppia di chiavi con il codice di attivazione.
     *
     * @return array{key_id: string, private_key: string}|null
     */
    public function attiva(string $codice, string $ambiente): ?array
    {
        $chiave = openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($chiave === false || ! openssl_pkey_export($chiave, $privata)) {
            Log::error('SatispayGateway: chiave RSA non generata');

            return null;
        }
        $dettagli = openssl_pkey_get_details($chiave);

        try {
            $risposta = Http::timeout(20)->acceptJson()->post('https://'.$this->host($ambiente).'/g_business/v1/authentication_keys', [
                'public_key' => $dettagli['key'] ?? '',
                'token' => $codice,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('SatispayGateway: attivazione non riuscita', ['error' => $e->getMessage()]);

            return null;
        }
        $keyId = $risposta->json('key_id');
        if (! $risposta->successful() || ! is_string($keyId)) {
            Log::warning('SatispayGateway: codice di attivazione rifiutato', ['status' => $risposta->status(), 'codice' => $risposta->json('code')]);

            return null;
        }

        return ['key_id' => $keyId, 'private_key' => $privata];
    }

    /** Pagina di Satispay su cui mandare chi paga, null se non si crea. */
    public function creaPagamento(PaymentGatewaySetting $config, Pagabile $pagabile, string $ritorno, string $notifica): ?string
    {
        $pagamento = $this->chiama($config, 'POST', '/g_business/v1/payments', [
            'flow' => 'MATCH_CODE',
            'amount_unit' => (int) round($pagabile->getImporto() * 100),
            'currency' => 'EUR',
            'external_code' => mb_substr($pagabile->getDescrizioneRiga(), 0, 50),
            'callback_url' => $notifica,
            'redirect_url' => $ritorno,
            'metadata' => array_filter([
                'tipo' => $pagabile->getPagabileTipo(),
                'pagabile_id' => $pagabile->getPagabileId(),
                'pagato_da' => $pagabile->getPagatoreAccountId(),
            ]),
        ]);
        $url = $pagamento['redirect_url'] ?? null;
        $id = $pagamento['id'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://') || ! is_string($id)) {
            return null;
        }
        PagamentoSatispay::allTenants()->firstOrCreate(['associazione_id' => $pagabile->getAssociazioneId(), 'pagamento_id' => $id]);

        return $url;
    }

    /**
     * Stato di un pagamento letto da Satispay: è l'unica fonte di cui fidarsi,
     * la notifica porta solo l'identificativo.
     *
     * @return array<string, mixed>|null
     */
    public function pagamento(PaymentGatewaySetting $config, string $id): ?array
    {
        return $this->chiama($config, 'GET', '/g_business/v1/payments/'.rawurlencode($id));
    }

    /**
     * @param  array<string, mixed>|null  $corpo
     * @return array<string, mixed>|null
     */
    private function chiama(PaymentGatewaySetting $config, string $metodo, string $percorso, ?array $corpo = null): ?array
    {
        $host = $this->host($config->satispay_mode);
        $json = $corpo !== null ? json_encode($corpo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '';
        $data = now()->utc()->format('D, d M Y H:i:s O');
        $digest = 'SHA-256='.base64_encode(hash('sha256', $json, true));
        $messaggio = '(request-target): '.strtolower($metodo).' '.$percorso."\nhost: {$host}\ndate: {$data}\ndigest: {$digest}";
        if (! openssl_sign($messaggio, $firma, $config->satispay_private_key, OPENSSL_ALGO_SHA256)) {
            Log::error('SatispayGateway: chiave privata non utilizzabile, ripetere l\'attivazione');

            return null;
        }

        try {
            $richiesta = Http::timeout(20)->acceptJson()->withHeaders([
                'Host' => $host,
                'Date' => $data,
                'Digest' => $digest,
                'Authorization' => sprintf('Signature keyId="%s", algorithm="rsa-sha256", headers="(request-target) host date digest", signature="%s"', $config->satispay_key_id, base64_encode($firma)),
            ]);
            $risposta = $corpo !== null
                ? $richiesta->withBody($json, 'application/json')->send($metodo, "https://{$host}{$percorso}")
                : $richiesta->send($metodo, "https://{$host}{$percorso}");
        } catch (ConnectionException $e) {
            Log::warning('SatispayGateway: nessuna risposta', ['error' => $e->getMessage()]);

            return null;
        }
        if (! $risposta->successful()) {
            Log::warning('SatispayGateway: richiesta rifiutata', ['percorso' => $percorso, 'status' => $risposta->status(), 'codice' => $risposta->json('code')]);

            return null;
        }
        $dati = $risposta->json();

        return is_array($dati) ? $dati : null;
    }

    private function host(string $ambiente): string
    {
        return self::HOST[$ambiente] ?? self::HOST['live'];
    }
}
