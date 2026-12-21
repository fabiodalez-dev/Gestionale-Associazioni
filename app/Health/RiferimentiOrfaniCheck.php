<?php

namespace App\Health;

use App\Support\RiferimentiOrfani;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Riferimenti a entità eliminate in tutte le associazioni (issue #63):
 * avviso se ce n'è almeno uno, con i conteggi per tipo nei meta.
 */
class RiferimentiOrfaniCheck extends Check
{
    public function run(): Result
    {
        $conteggi = app(RiferimentiOrfani::class)->conta();
        $totale = $conteggi['totale'];

        $risultato = Result::make()
            ->meta($conteggi)
            ->shortSummary((string) $totale);

        if ($totale > 0) {
            return $risultato->warning("{$totale} configurazioni puntano a dati eliminati (preset, gruppi, sedi degli operatori, campi della preiscrizione).");
        }

        return $risultato->ok();
    }
}
