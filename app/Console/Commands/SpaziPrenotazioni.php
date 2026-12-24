<?php

namespace App\Console\Commands;

use App\Models\PrenotazioneSpazio;
use App\Notifications\SpaziRisorse\PrenotazioneSpazioNotification;
use App\Services\SpaziRisorse\PrenotazioneSoci;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Prenotazioni degli spazi fatte dai soci: libera quelle non pagate in
 * tempo, toglie le quote di quelle annullate, manda il promemoria.
 */
class SpaziPrenotazioni extends Command
{
    protected $signature = 'spazi:prenotazioni';

    protected $description = 'Libera gli spazi non pagati in tempo e ricorda le prenotazioni del giorno dopo';

    public function handle(PrenotazioneSoci $soci): int
    {
        $liberate = $this->perOgni($this->prenotazioni(PrenotazioneSpazio::STATO_CONFERMATA)->where('paga_entro', '<', now()),
            fn (PrenotazioneSpazio $p): bool => $soci->liberaNonPagata($p));

        $this->perOgni($this->prenotazioni(PrenotazioneSpazio::STATO_ANNULLATA)
            ->whereHas('quota', fn (Builder $q) => $q->withoutGlobalScopes()->whereNull('data_pagamento')->where('payment_token_expires', '<', now()->subDay())),
            function (PrenotazioneSpazio $p) use ($soci): bool {
                $soci->pulisci($p);

                return true;
            });

        // Chi ha prenotato da poco non ha bisogno del promemoria
        $adesso = $soci->adesso();
        $ricordate = $this->perOgni($this->prenotazioni(PrenotazioneSpazio::STATO_CONFERMATA)->whereNull('promemoria_at')
            ->whereBetween('dal', [$adesso, $adesso->addDay()])->where('created_at', '<', now()->subHours(12)),
            function (PrenotazioneSpazio $p) use ($soci): bool {
                $p->forceFill(['promemoria_at' => now()])->save();
                $soci->avvisa($p, PrenotazioneSpazioNotification::ESITO_PROMEMORIA);

                return true;
            });
        $this->info("Orari liberati: {$liberate}. Promemoria: {$ricordate}.");

        return self::SUCCESS;
    }

    /** @return Builder<PrenotazioneSpazio> */
    private function prenotazioni(string $stato): Builder
    {
        return PrenotazioneSpazio::query()->withoutGlobalScopes()->whereNotNull('socio_id')->where('stato', $stato);
    }

    /**
     * @param  Builder<PrenotazioneSpazio>  $query
     * @param  callable(PrenotazioneSpazio): bool  $azione
     */
    private function perOgni(Builder $query, callable $azione): int
    {
        $fatte = 0;
        foreach ($query->orderBy('dal')->limit(500)->get() as $prenotazione) {
            try {
                $fatte += $azione($prenotazione) ? 1 : 0;
            } catch (\Throwable $e) {
                // Una non riuscita non ferma le altre: si riprova al prossimo giro
                report($e);
            }
        }

        return $fatte;
    }
}
