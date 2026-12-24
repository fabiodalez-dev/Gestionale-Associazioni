<?php

namespace App\Services\Pagamenti\Gateways;

use App\Models\DonazioneRicorrente;
use App\Models\PaymentGatewaySetting;
use App\Services\Economia\DonazioniRicorrenti;
use App\Services\Pagamenti\Pagabile;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * Implementazione Stripe (stripe-php, Checkout Session) sull'astrazione
 * Pagabile (Quota e Prenotazione): stessa sessione, metadata diversi.
 */
class StripeGateway implements StripeGatewayInterface
{
    public function createCheckoutSession(
        PaymentGatewaySetting $config,
        Pagabile $pagabile,
        string $successUrl,
        string $cancelUrl
    ): ?string {
        try {
            $client = new StripeClient($config->stripe_secret_key);

            $session = $client->checkout->sessions->create(
                $this->buildCheckoutParams($config, $pagabile, $successUrl, $cancelUrl)
            );

            return $session->url;
        } catch (ApiErrorException $e) {
            Log::error('StripeGateway::createCheckoutSession', [
                'pagabile_tipo' => $pagabile->getPagabileTipo(),
                'pagabile_id' => $pagabile->getPagabileId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Parametri della Checkout Session (estratti per testabilità senza API).
     *
     * Metadata: {tipo, pagabile_id, associazione_id} + quota_id SOLO se
     * tipo=quota (retrocompatibilità con il webhook handler legacy) e
     * pagato_da se l'account che paga è noto.
     *
     * @return array<string, mixed>
     */
    public function buildCheckoutParams(
        PaymentGatewaySetting $config,
        Pagabile $pagabile,
        string $successUrl,
        string $cancelUrl
    ): array {
        $metadata = [
            'tipo' => $pagabile->getPagabileTipo(),
            'pagabile_id' => $pagabile->getPagabileId(),
            'associazione_id' => $pagabile->getAssociazioneId(),
        ];

        if ($pagabile->getPagabileTipo() === Pagabile::TIPO_QUOTA) {
            $metadata['quota_id'] = $pagabile->getPagabileId();
        }

        if ($pagabile->getPagatoreAccountId() !== null) {
            $metadata['pagato_da'] = $pagabile->getPagatoreAccountId();
        }

        $params = [
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => [
                    'currency' => strtolower($config->valuta ?: 'eur'),
                    'product_data' => [
                        'name' => $pagabile->getDescrizioneRiga(),
                    ],
                    // round, non cast: evita errori di floating point sui centesimi
                    'unit_amount' => (int) round($pagabile->getImporto() * 100),
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            // Fondamentale: il webhook risale a tenant ed entità da questi metadata
            'metadata' => $metadata,
        ];

        $email = $pagabile->getEmailPagatore();

        if (filled($email)) {
            $params['customer_email'] = $email;
        }

        return $params;
    }

    public function createSubscriptionCheckout(
        PaymentGatewaySetting $config,
        DonazioneRicorrente $ricorrenza,
        string $successUrl,
        string $cancelUrl
    ): ?string {
        $metadata = [
            'tipo' => DonazioniRicorrenti::TIPO,
            'pagabile_id' => $ricorrenza->id,
            'associazione_id' => $ricorrenza->associazione_id,
        ];

        try {
            return (new StripeClient($config->stripe_secret_key))->checkout->sessions->create([
                'mode' => 'subscription',
                'line_items' => [[
                    'price_data' => [
                        'currency' => strtolower($config->valuta ?: 'eur'),
                        'product_data' => ['name' => 'Donazione liberale'],
                        'unit_amount' => (int) round((float) $ricorrenza->importo * 100),
                        'recurring' => ['interval' => $ricorrenza->frequenza],
                    ],
                    'quantity' => 1,
                ]],
                'customer_email' => $ricorrenza->donatore_email,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => $metadata,
                // Copiati da Stripe sull'abbonamento e su ogni sua fattura
                'subscription_data' => ['metadata' => $metadata],
            ])->url;
        } catch (ApiErrorException $e) {
            Log::error('StripeGateway::createSubscriptionCheckout', ['ricorrenza_id' => $ricorrenza->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function commissione(PaymentGatewaySetting $config, string $transazione): ?float
    {
        try {
            $client = new StripeClient($config->stripe_secret_key);
            // Donazione che si ripete: dalla fattura al suo pagamento
            $pagamento = str_starts_with($transazione, 'in_')
                ? data_get($client->invoicePayments->all(['invoice' => $transazione, 'status' => 'paid', 'limit' => 1])->toArray(), 'data.0.payment.payment_intent')
                : $transazione;
            if (! is_string($pagamento) || ! str_starts_with($pagamento, 'pi_')) {
                return null;
            }

            return self::commissioneDa($client->paymentIntents->retrieve($pagamento, ['expand' => ['latest_charge.balance_transaction']])->toArray(), (string) ($config->valuta ?: 'eur'));
        } catch (ApiErrorException|\InvalidArgumentException $e) {
            Log::warning('StripeGateway::commissione', ['transazione' => $transazione, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * La commissione arriva poco dopo il pagamento; in un'altra valuta non è
     * confrontabile con l'incasso.
     *
     * @param  array<string, mixed>  $pagamento
     */
    public static function commissioneDa(array $pagamento, string $valuta): ?float
    {
        $saldo = data_get($pagamento, 'latest_charge.balance_transaction');

        return is_array($saldo) && is_int($saldo['fee'] ?? null) && strtolower((string) ($saldo['currency'] ?? '')) === strtolower($valuta)
            ? round($saldo['fee'] / 100, 2)
            : null;
    }

    public function cancelSubscription(PaymentGatewaySetting $config, string $subscriptionId): bool
    {
        try {
            (new StripeClient($config->stripe_secret_key))->subscriptions->cancel($subscriptionId);

            return true;
        } catch (InvalidRequestException $e) {
            // Abbonamento già chiuso o cancellato dalla dashboard
            return $e->getStripeCode() === 'resource_missing';
        } catch (ApiErrorException $e) {
            Log::error('StripeGateway::cancelSubscription', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function constructWebhookEvent(string $payload, string $signatureHeader, string $webhookSecret): ?array
    {
        try {
            $event = Webhook::constructEvent($payload, $signatureHeader, $webhookSecret);

            return $event->toArray();
        } catch (SignatureVerificationException|\UnexpectedValueException $e) {
            Log::warning('StripeGateway: firma webhook non valida', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
