<?php

namespace App\Services\Economia;

use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\PaymentGatewaySetting;
use App\Services\Pagamenti\EsitoWebhook;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Donazioni mensili o annuali con un abbonamento Stripe: gli addebiti li fa
 * Stripe, qui arrivano gli eventi firmati (PaymentService li ha già
 * verificati).
 */
class DonazioniRicorrenti
{
    public const TIPO = 'donazione_ricorrente';

    public function __construct(
        private readonly StripeGatewayInterface $stripe,
        private readonly DonazioneService $donazioni,
    ) {}

    public function avvia(DonazioneRicorrente $ricorrenza, string $ritorno, string $annulla): ?string
    {
        $config = PaymentGatewaySetting::forTenant($ricorrenza->associazione_id);

        return $config !== null && $config->accettaDonazioniRicorrenti()
            ? $this->stripe->createSubscriptionCheckout($config, $ricorrenza, $ritorno, $annulla)
            : null;
    }

    /**
     * @param  array<string, mixed>  $oggetto  sessione, fattura o abbonamento dell'evento
     */
    public function evento(string $tipoEvento, array $oggetto, string $associazioneId): EsitoWebhook
    {
        $metadati = self::metadati($oggetto);
        if (($metadati['tipo'] ?? null) !== self::TIPO) {
            // Fatture e abbonamenti Stripe creati fuori dal gestionale
            return EsitoWebhook::OK;
        }
        $id = (string) ($metadati['pagabile_id'] ?? '');

        /** @var DonazioneRicorrente|null $ricorrenza */
        $ricorrenza = DB::transaction(function () use ($tipoEvento, $oggetto, $id, $associazioneId): ?DonazioneRicorrente {
            $ricorrenza = DonazioneRicorrente::allTenants()->where('associazione_id', $associazioneId)->lockForUpdate()->find($id);
            if ($ricorrenza === null) {
                Log::warning('DonazioniRicorrenti: evento per una donazione ricorrente inesistente', ['ricorrenza_id' => $id, 'evento' => $tipoEvento]);

                return null;
            }

            match ($tipoEvento) {
                'checkout.session.completed' => $this->attiva($ricorrenza, data_get($oggetto, 'subscription')),
                'invoice.paid' => $this->addebito($ricorrenza, $oggetto),
                'customer.subscription.deleted' => $this->chiudi($ricorrenza),
                default => null,
            };

            return $ricorrenza;
        });
        if ($ricorrenza === null) {
            return EsitoWebhook::IGNORATO;
        }
        // Fermata prima che Stripe comunicasse l'abbonamento: si chiude adesso,
        // e se Stripe non risponde l'evento torna
        if ($tipoEvento !== 'customer.subscription.deleted' && $ricorrenza->stato === DonazioneRicorrente::STATO_TERMINATA && ! $this->chiudiSuStripe($ricorrenza)) {
            return EsitoWebhook::FALLITO;
        }

        return EsitoWebhook::OK;
    }

    /** Ferma gli addebiti futuri. Falso se Stripe non risponde. */
    public function termina(DonazioneRicorrente $ricorrenza): bool
    {
        if ($ricorrenza->stato === DonazioneRicorrente::STATO_TERMINATA) {
            return true;
        }
        // In attesa non c'è ancora un abbonamento: se il pagamento arriva dopo
        // lo chiude evento(). Attiva senza abbonamento è un dato mancante
        if (filled($ricorrenza->stripe_subscription_id) ? ! $this->chiudiSuStripe($ricorrenza) : $ricorrenza->stato === DonazioneRicorrente::STATO_ATTIVA) {
            return false;
        }
        $this->chiudi($ricorrenza);

        return true;
    }

    private function chiudiSuStripe(DonazioneRicorrente $ricorrenza): bool
    {
        $config = PaymentGatewaySetting::forTenant($ricorrenza->associazione_id);

        return $config !== null && filled($ricorrenza->stripe_subscription_id) && $this->stripe->cancelSubscription($config, $ricorrenza->stripe_subscription_id);
    }

    private function attiva(DonazioneRicorrente $ricorrenza, mixed $abbonamento): void
    {
        // Un id, oppure l'oggetto intero
        $abbonamento = is_array($abbonamento) ? ($abbonamento['id'] ?? null) : $abbonamento;
        $ricorrenza->update(array_filter([
            'stato' => $ricorrenza->stato === DonazioneRicorrente::STATO_TERMINATA ? null : DonazioneRicorrente::STATO_ATTIVA,
            'stripe_subscription_id' => is_string($abbonamento) ? $abbonamento : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $fattura
     */
    private function addebito(DonazioneRicorrente $ricorrenza, array $fattura): void
    {
        $this->attiva($ricorrenza, data_get($fattura, 'parent.subscription_details.subscription') ?? data_get($fattura, 'subscription'));
        $importo = (int) ($fattura['amount_paid'] ?? 0) / 100;
        $transazione = (string) ($fattura['id'] ?? '');
        if ($importo <= 0 || $transazione === '' || Donazione::allTenants()->where('gateway', 'stripe')->where('transaction_id', $transazione)->exists()) {
            return;
        }

        $pagata = data_get($fattura, 'status_transitions.paid_at');
        $this->donazioni->registraPagata([
            'associazione_id' => $ricorrenza->associazione_id,
            'ricorrenza_id' => $ricorrenza->id,
            'donatore_nome' => $ricorrenza->donatore_nome,
            'donatore_email' => $ricorrenza->donatore_email,
            'donatore_codice_fiscale' => $ricorrenza->donatore_codice_fiscale,
            'anonimo' => $ricorrenza->anonimo,
            'no_precompilata' => $ricorrenza->no_precompilata,
            'importo' => $importo,
            'gateway' => 'stripe',
            'transaction_id' => $transazione,
            'pagata_at' => is_int($pagata) ? Carbon::createFromTimestamp($pagata, (string) config('app.timezone')) : now(),
        ]);
    }

    private function chiudi(DonazioneRicorrente $ricorrenza): void
    {
        $ricorrenza->update(['stato' => DonazioneRicorrente::STATO_TERMINATA, 'terminata_il' => $ricorrenza->terminata_il ?? now()]);
    }

    /**
     * Metadati dell'evento: sull'oggetto per sessioni e abbonamenti, nei
     * dettagli dell'abbonamento per le fatture (il punto cambia con la
     * versione dell'API).
     *
     * @param  array<string, mixed>  $oggetto
     * @return array<string, mixed>
     */
    public static function metadati(array $oggetto): array
    {
        foreach (['metadata', 'parent.subscription_details.metadata', 'subscription_details.metadata'] as $percorso) {
            $metadati = data_get($oggetto, $percorso);
            if (is_array($metadati) && isset($metadati['associazione_id'])) {
                return $metadati;
            }
        }

        return [];
    }
}
