<?php

namespace App\Health;

use App\Services\Integrita\IntegritaService;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Integrità dei dati (issue #67): legge il riepilogo salvato dal comando
 * notturno integrita:verifica, senza rifare le query. Avviso se ci sono
 * anomalie.
 */
class IntegritaDatiCheck extends Check
{
    public function run(): Result
    {
        $riepilogo = app(IntegritaService::class)->riepilogoSalvato();

        if ($riepilogo === null) {
            return Result::make()->shortSummary('non eseguito')->ok('Il controllo notturno non è ancora stato eseguito.');
        }

        $totale = (int) $riepilogo['totale'];
        $risultato = Result::make()
            ->meta(['totale' => $totale, 'aggiornato_il' => $riepilogo['aggiornato_il']])
            ->shortSummary((string) $totale);

        return $totale > 0
            ? $risultato->warning("{$totale} anomalie nei dati: vedi la pagina Integrità dei dati.")
            : $risultato->ok();
    }
}
