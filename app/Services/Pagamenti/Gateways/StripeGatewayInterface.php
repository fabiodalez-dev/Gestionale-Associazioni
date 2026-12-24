<?php

namespace App\Services\Pagamenti\Gateways;

use App\Models\DonazioneRicorrente;
use App\Models\PaymentGatewaySetting;
use App\Services\Pagamenti\Pagabile;

/**
 * Astrazione del gateway Stripe (mockata nei test).
 */
interface StripeGatewayInterface
{
    /**
     * Crea una Checkout Session Stripe per il pagabile (Quota o Prenotazione).
     *
     * I metadata della sessione sono {tipo, pagabile_id, associazione_id,
     * quota_id solo se tipo=quota}: il webhook risale a tenant ed entità da lì.
     *
     * @return string|null URL di checkout su cui redirigere il pagatore (null su errore API)
     */
    public function createCheckoutSession(
        PaymentGatewaySetting $config,
        Pagabile $pagabile,
        string $successUrl,
        string $cancelUrl
    ): ?string;

    /**
     * Checkout di un abbonamento per una donazione che si ripete.
     *
     * @return string|null URL di checkout (null su errore API)
     */
    public function createSubscriptionCheckout(
        PaymentGatewaySetting $config,
        DonazioneRicorrente $ricorrenza,
        string $successUrl,
        string $cancelUrl
    ): ?string;

    /** Commissione di un pagamento (pi_…) o di una fattura (in_…), null se non è ancora nota. */
    public function commissione(PaymentGatewaySetting $config, string $transazione): ?float;

    /** Vero se l'abbonamento non farà altri addebiti. */
    public function cancelSubscription(PaymentGatewaySetting $config, string $subscriptionId): bool;

    /**
     * Verifica la firma del webhook e restituisce l'evento come array.
     *
     * @return array<string, mixed>|null null se firma o payload non validi
     */
    public function constructWebhookEvent(string $payload, string $signatureHeader, string $webhookSecret): ?array;
}
