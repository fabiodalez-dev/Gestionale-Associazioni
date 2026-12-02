<?php

namespace App\Health;

use App\Services\Installer\AllineamentoSchemaService;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Esito dell'ultimo allineamento dello schema (app:allinea-schema o primo
 * caricamento dopo un aggiornamento), letto dal marcatore: errori → failed,
 * marcatore assente o di un'altra versione → warning, colonne aggiunte
 * senza i loro indici o vincoli (UNIQUE, KEY, FOREIGN KEY) → warning,
 * altrimenti ok. Tabelle, colonne e indici finiscono nei meta.
 */
class SchemaAllineatoCheck extends Check
{
    public function run(): Result
    {
        $marcatore = app(AllineamentoSchemaService::class)->marcatore();
        $esito = $marcatore['esito'] ?? null;
        $versione = AllineamentoSchemaService::versioneApp();
        $errori = (array) ($esito['errori'] ?? []);
        $indici = (array) ($esito['indici_non_applicati'] ?? []);

        $risultato = Result::make()->meta([
            'versione_installata' => $versione,
            'versione_allineata' => $marcatore['versione'] ?? null,
            'data' => $marcatore['data'] ?? null,
            'tabelle_aggiunte' => (array) ($esito['tabelle_aggiunte'] ?? []),
            'colonne_aggiunte' => (array) ($esito['colonne_aggiunte'] ?? []),
            'indici_non_applicati' => $indici,
            'errori' => $errori,
        ]);

        if (! is_array($esito)) {
            return $risultato->shortSummary('mai eseguito')
                ->warning('Allineamento dello schema mai eseguito: lancia php artisan app:allinea-schema.');
        }

        if ($errori !== []) {
            return $risultato->shortSummary(count($errori).' errori')
                ->failed('Allineamento dello schema con errori: '.implode(' | ', array_slice($errori, 0, 3)));
        }

        if (($marcatore['versione'] ?? null) !== $versione) {
            return $risultato->shortSummary('da rifare')
                ->warning(sprintf('Schema allineato per la versione %s, installata la %s: si riallinea al prossimo caricamento o con php artisan app:allinea-schema.', (string) ($marcatore['versione'] ?? '?'), $versione));
        }

        if ($indici !== []) {
            return $risultato->shortSummary(count($indici).' indici mancanti')
                ->warning('Colonne ricreate senza i loro indici o vincoli (da aggiungere a mano, i duplicati non sono più bloccati): '.implode(' | ', array_slice($indici, 0, 3)));
        }

        $aggiunte = count((array) ($esito['tabelle_aggiunte'] ?? [])) + count((array) ($esito['colonne_aggiunte'] ?? []));

        return $risultato->shortSummary($aggiunte > 0 ? "{$aggiunte} aggiunte" : 'allineato')->ok();
    }
}
