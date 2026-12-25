<?php

namespace App\Services\Pagamenti\Gateways;

use App\Models\PaymentGatewaySetting;
use App\Models\RimborsoPrenotazione;
use App\Services\Pagamenti\CustomIdPayPal;
use App\Services\Pagamenti\EsitoRimborso;
use App\Services\Pagamenti\Pagabile;
use Illuminate\Support\Facades\Log;
use Srmklive\PayPal\Exceptions\PayPalApiException;
use Srmklive\PayPal\Services\PayPal as PayPalClient;

/**
 * Implementazione PayPal (srmklive/paypal, Orders API v2) sull'astrazione
 * Pagabile (Quota, Prenotazione e Donazione), con verifica firma webhook
 * obbligatoria (fix sicurezza §8.4 della spec).
 */
class PayPalGateway implements PayPalGatewayInterface, RimborsaOnline
{
    /** Header di firma che PayPal invia con ogni webhook (chiavi in minuscolo). */
    private const HEADER_FIRMA = [
        'paypal-auth-algo',
        'paypal-cert-url',
        'paypal-transmission-id',
        'paypal-transmission-sig',
        'paypal-transmission-time',
    ];

    public function createOrder(
        PaymentGatewaySetting $config,
        Pagabile $pagabile,
        string $returnUrl,
        string $cancelUrl
    ): ?string {
        try {
            $provider = $this->provider($config);

            $order = $provider->createOrder(
                $this->buildOrderPayload($config, $pagabile, $returnUrl, $cancelUrl)
            );

            if (! is_array($order) || empty($order['id'])) {
                Log::error('PayPalGateway::createOrder: risposta non valida', [
                    'pagabile_tipo' => $pagabile->getPagabileTipo(),
                    'pagabile_id' => $pagabile->getPagabileId(),
                ]);

                return null;
            }

            foreach ((array) ($order['links'] ?? []) as $link) {
                if (($link['rel'] ?? null) === 'approve' && ! empty($link['href'])) {
                    return $link['href'];
                }
            }

            // Fallback legacy se manca il link approve
            $base = $config->paypal_mode === 'live'
                ? 'https://www.paypal.com/checkoutnow?token='
                : 'https://www.sandbox.paypal.com/checkoutnow?token=';

            return $base.$order['id'];
        } catch (\Throwable $e) {
            Log::error('PayPalGateway::createOrder', [
                'pagabile_tipo' => $pagabile->getPagabileTipo(),
                'pagabile_id' => $pagabile->getPagabileId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Payload dell'ordine PayPal (estratto per testabilità senza API).
     *
     * custom_id: vedi CustomIdPayPal.
     *
     * @return array<string, mixed>
     */
    public function buildOrderPayload(
        PaymentGatewaySetting $config,
        Pagabile $pagabile,
        string $returnUrl,
        string $cancelUrl
    ): array {
        return [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => [
                    'currency_code' => strtoupper($config->valuta ?: 'EUR'),
                    'value' => number_format($pagabile->getImporto(), 2, '.', ''),
                ],
                // Chiave di correlazione per il webhook
                'custom_id' => CustomIdPayPal::componi($pagabile),
                'description' => $pagabile->getDescrizioneRiga(),
            ]],
            // Migliorìa rispetto al legacy: ritorno esplicito sulla pagina di pagamento
            'application_context' => [
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ],
        ];
    }

    public function captureOrder(PaymentGatewaySetting $config, string $orderId): ?array
    {
        try {
            $provider = $this->provider($config);
            $result = $provider->capturePaymentOrder($orderId);

            return is_array($result) ? $result : null;
        } catch (\Throwable $e) {
            Log::error('PayPalGateway::captureOrder', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function showOrderDetails(PaymentGatewaySetting $config, string $orderId): ?array
    {
        try {
            $provider = $this->provider($config);
            $result = $provider->showOrderDetails($orderId);

            return is_array($result) ? $result : null;
        } catch (\Throwable $e) {
            Log::error('PayPalGateway::showOrderDetails', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function commissione(PaymentGatewaySetting $config, string $captureId): ?float
    {
        try {
            $capture = $this->provider($config)->showCapturedPaymentDetails($captureId);

            return is_array($capture) ? self::commissioneDa($capture, (string) ($config->valuta ?: 'EUR')) : null;
        } catch (\Throwable $e) {
            Log::warning('PayPalGateway::commissione', ['capture_id' => $captureId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @param array<string, mixed> $capture */
    public static function commissioneDa(array $capture, string $valuta): ?float
    {
        $commissione = data_get($capture, 'seller_receivable_breakdown.paypal_fee');

        return is_array($commissione) && is_numeric($commissione['value'] ?? null) && strtoupper((string) ($commissione['currency_code'] ?? '')) === strtoupper($valuta)
            ? round((float) $commissione['value'], 2)
            : null;
    }

    public function verifyWebhookSignature(PaymentGatewaySetting $config, array $headers, array $event): bool
    {
        if (blank($config->paypal_webhook_id)) {
            // Fail closed: senza webhook_id non è possibile verificare la firma,
            // quindi il webhook viene rifiutato (il capture server-side da solo
            // non basta: un ordine può essere creato con il solo client_id pubblico)
            Log::warning('PayPalGateway: paypal_webhook_id non configurato, webhook rifiutato', [
                'associazione_id' => $config->associazione_id,
            ]);

            return false;
        }

        // Un webhook vero di PayPal porta sempre tutti gli header di firma:
        // senza, la verifica fallirebbe comunque, e si risparmiano la
        // richiesta del token OAuth e quella di verifica con le credenziali
        // del tenant (una POST anonima non deve costare due chiamate a PayPal)
        $firma = [];

        foreach (self::HEADER_FIRMA as $header) {
            $valore = $headers[$header] ?? null;

            if (! is_string($valore) || trim($valore) === '') {
                return false;
            }

            $firma[$header] = $valore;
        }

        try {
            $provider = $this->provider($config);

            $response = $provider->verifyWebHook([
                'auth_algo' => $firma['paypal-auth-algo'],
                'cert_url' => $firma['paypal-cert-url'],
                'transmission_id' => $firma['paypal-transmission-id'],
                'transmission_sig' => $firma['paypal-transmission-sig'],
                'transmission_time' => $firma['paypal-transmission-time'],
                'webhook_id' => $config->paypal_webhook_id,
                'webhook_event' => $event,
            ]);

            return is_array($response) && ($response['verification_status'] ?? null) === 'SUCCESS';
        } catch (\Throwable $e) {
            Log::error('PayPalGateway::verifyWebhookSignature', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function rimborsa(PaymentGatewaySetting $config, RimborsoPrenotazione $rimborso, string $transazione): EsitoRimborso
    {
        try {
            // Un tentativo solo: se la risposta si perde decide una persona
            $provider = $this->provider($config, 0)->withExceptions();
        } catch (\Throwable $e) {
            Log::warning('PayPalGateway::rimborsa', ['rimborso_id' => $rimborso->id, 'error' => $e->getMessage()]);

            return EsitoRimborso::rifiutato('Collegamento con PayPal non riuscito: il rimborso non è partito.');
        }

        try {
            $provider->setRequestHeader('PayPal-Request-Id', (string) $rimborso->online_chiave);

            return $this->esitoDi($provider->refundCapturedPayment($transazione, '', (float) $rimborso->importo, 'Rimborso della prenotazione'));
        } catch (PayPalApiException $e) {
            $status = $e->getHttpStatus();
            $motivo = data_get($e->getPayPalError(), 'details.0.issue') ?? data_get($e->getPayPalError(), 'name');
            Log::warning('PayPalGateway::rimborsa', ['rimborso_id' => $rimborso->id, 'status' => $status, 'motivo' => $motivo]);

            return match (true) {
                in_array($motivo, ['REFUND_AMOUNT_EXCEEDED', 'CAPTURE_FULLY_REFUNDED'], true) => EsitoRimborso::incerto('Per PayPal questo pagamento è già stato rimborsato, tutto o in parte: controlla sul suo sito.'),
                $status < 400, $status === 409, $status >= 500 => EsitoRimborso::incerto('PayPal non ha dato una risposta certa.'),
                $motivo === 'TRANSACTION_DISPUTED' => EsitoRimborso::rifiutato('Il pagamento è contestato: PayPal non lo rimborsa.'),
                default => EsitoRimborso::rifiutato('PayPal ha rifiutato il rimborso ('.(is_string($motivo) ? $motivo : 'errore '.$status).').'),
            };
        } catch (\Throwable $e) {
            Log::warning('PayPalGateway::rimborsa', ['rimborso_id' => $rimborso->id, 'error' => $e->getMessage()]);

            return EsitoRimborso::incerto('PayPal non ha dato una risposta certa.');
        }
    }

    public function statoRimborso(PaymentGatewaySetting $config, RimborsoPrenotazione $rimborso, string $transazione): EsitoRimborso
    {
        try {
            $provider = $this->provider($config)->withExceptions();
            if ($rimborso->online_id !== null) {
                return $this->esitoDi($provider->showRefundDetails($rimborso->online_id));
            }

            return data_get($provider->showCapturedPaymentDetails($transazione), 'status') === 'REFUNDED'
                ? EsitoRimborso::fatto(null)
                : EsitoRimborso::incerto('Su PayPal il pagamento non risulta rimborsato per intero.');
        } catch (\Throwable $e) {
            Log::warning('PayPalGateway::statoRimborso', ['rimborso_id' => $rimborso->id, 'error' => $e->getMessage()]);

            return EsitoRimborso::incerto('PayPal non risponde: riprova più tardi.');
        }
    }

    private function esitoDi(mixed $risposta): EsitoRimborso
    {
        $id = data_get($risposta, 'id');
        if (! is_string($id) || $id === '') {
            return EsitoRimborso::incerto('PayPal non ha dato una risposta certa.');
        }
        $quando = data_get($risposta, 'create_time');

        return match (data_get($risposta, 'status')) {
            'COMPLETED' => EsitoRimborso::fatto($id, is_string($quando) ? $quando : null),
            'PENDING' => EsitoRimborso::inCorso($id),
            'FAILED', 'CANCELLED' => EsitoRimborso::rifiutato('Il rimborso su PayPal non è riuscito.', $id),
            default => EsitoRimborso::incerto('PayPal non ha dato una risposta certa.'),
        };
    }

    protected function provider(PaymentGatewaySetting $config, int $tentativi = 2): PayPalClient
    {
        $mode = $config->paypal_mode === 'live' ? 'live' : 'sandbox';

        $provider = new PayPalClient([
            'mode' => $mode,
            $mode => [
                'client_id' => (string) $config->paypal_client_id,
                'client_secret' => $config->paypal_client_secret,
                'app_id' => '',
            ],
            'payment_action' => 'Sale',
            'currency' => strtoupper($config->valuta ?: 'EUR'),
            'notify_url' => '',
            'locale' => 'it_IT',
            'validate_ssl' => true,
            // Quante volte la libreria riprova da sola
            'max_retries' => $tentativi,
        ]);
        $this->prepara($provider);

        $provider->getAccessToken();

        return $provider;
    }

    /** Le prove mettono qui risposte simulate. */
    protected function prepara(PayPalClient $provider): void {}
}
