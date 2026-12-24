<?php

namespace App\Services\Economia;

use App\Models\Lettera;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\Socio;
use App\Notifications\Economia\SollecitoQuotaNotification;
use App\Services\Pagamenti\PaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Solleciti quote non pagate (f.16 del piano "Gestione 2"): email
 * brandizzata col link di pagamento, singola o in blocco, con tracking
 * in promemoria_inviati (tipo 'sollecito_quota', step = anno della
 * quota) per conteggio solleciti e data ultimo invio per quota.
 */
class SollecitoQuoteService
{
    /** Tipo del tracking in promemoria_inviati (f.16). */
    public const TIPO_SOLLECITO_QUOTA = 'sollecito_quota';

    public function __construct(protected PaymentService $payments) {}

    /**
     * Invia il sollecito per una quota non pagata.
     *
     * @return bool true se il sollecito è stato inviato, false se la
     *              quota non è sollecitabile (pagata, socio cessato,
     *              senza email o con opt-out).
     */
    public function invia(Quota $quota): bool
    {
        // Solo le quote sociali si sollecitano (corsi e carnet: modalità ASD)
        if ($quota->data_pagamento !== null || ! $quota->isAssociativa()) {
            return false;
        }

        /** @var Socio|null $socio */
        $socio = $quota->socio()->first();

        // Ai soci cessati (radiati, deceduti, trasferiti) nessun sollecito:
        // la quota resta da pagare ma il rapporto associativo è chiuso
        if ($socio === null || $socio->isCessato()) {
            return false;
        }
        $indirizzo = self::indirizzo($socio);
        if ($indirizzo === null) {
            return false;
        }

        // Link di pagamento: riusa il token valido o ne genera uno nuovo
        $paymentUrl = $this->paymentUrl($quota);

        $avviso = new SollecitoQuotaNotification($quota->fresh() ?? $quota, $paymentUrl);
        filled($socio->email) ? $socio->notify($avviso) : Notification::route('mail', $indirizzo)->notify($avviso);

        $this->traccia($quota, $socio);

        return true;
    }

    /** Email a cui va il sollecito: per un minorenne che non ne ha una, quella di chi ne ha la tutela. */
    public static function indirizzo(Socio $socio): ?string
    {
        if (blank($socio->email) && $socio->isMinorenne()) {
            return blank($socio->tutore_email) || $socio->email_opt_out ? null : $socio->tutore_email;
        }

        return $socio->riceveEmail() ? $socio->email : null;
    }

    /** Un sollecito su carta vale come quello per email. */
    public function tracciaLettera(Lettera $lettera, int $anno): void
    {
        foreach ($lettera->destinatari()->pluck('socio_id') as $socioId) {
            $this->registra($lettera->associazione_id, $socioId, $anno);
        }
    }

    /**
     * Sollecito in blocco: ritorna [inviati, saltati].
     *
     * @param  iterable<Quota>  $quote
     * @return array{0: int, 1: int}
     */
    public function inviaBulk(iterable $quote): array
    {
        $inviati = 0;
        $saltati = 0;

        foreach ($quote as $quota) {
            try {
                $this->invia($quota) ? $inviati++ : $saltati++;
            } catch (\Throwable $e) {
                $saltati++;
                Log::warning('SollecitoQuoteService::inviaBulk', [
                    'quota_id' => $quota->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [$inviati, $saltati];
    }

    /**
     * Conteggio solleciti e data ultimo invio per quota: chiave logica
     * (socio, tipo sollecito_quota, step = anno della quota).
     *
     * @param  iterable<Quota>  $quote
     * @return array<string, array{conteggio: int, ultimo: Carbon|null}>
     */
    public function statoSolleciti(iterable $quote): array
    {
        $quote = collect($quote);

        if ($quote->isEmpty()) {
            return [];
        }

        $righe = PromemoriaInviato::query()
            ->where('tipo', self::TIPO_SOLLECITO_QUOTA)
            ->whereIn('socio_id', $quote->pluck('socio_id')->filter()->unique())
            ->whereIn('step', $quote->pluck('anno')->unique())
            ->get()
            ->groupBy(fn (PromemoriaInviato $p) => $p->socio_id.'|'.$p->step);

        $stato = [];

        foreach ($quote as $quota) {
            $gruppo = $righe->get($quota->socio_id.'|'.$quota->anno, collect());

            $stato[$quota->id] = [
                'conteggio' => $gruppo->count(),
                'ultimo' => $gruppo->max('inviato_at'),
            ];
        }

        return $stato;
    }

    /**
     * URL pubblico di pagamento: riusa il token ancora valido o ne
     * genera uno nuovo (best-effort: senza URL il sollecito parte
     * comunque con le istruzioni alternative).
     */
    protected function paymentUrl(Quota $quota): ?string
    {
        try {
            $tokenValido = filled($quota->payment_token)
                && $quota->payment_token_expires !== null
                && $quota->payment_token_expires->isFuture();

            if (! $tokenValido) {
                $this->payments->generatePaymentToken($quota);
            }

            return $this->payments->paymentUrl($quota->fresh() ?? $quota);
        } catch (\Throwable $e) {
            Log::warning('SollecitoQuoteService::paymentUrl', [
                'quota_id' => $quota->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Tracking del sollecito in promemoria_inviati (f.16).
     */
    protected function traccia(Quota $quota, Socio $socio): void
    {
        $this->registra($quota->associazione_id, $socio->id, (int) $quota->anno);
    }

    private function registra(string $associazioneId, string $socioId, int $anno): void
    {
        PromemoriaInviato::create([
            'associazione_id' => $associazioneId,
            'socio_id' => $socioId,
            'tessera_id' => null,
            'tipo' => self::TIPO_SOLLECITO_QUOTA,
            'step' => $anno,
            'inviato_at' => now(),
        ]);
    }
}
