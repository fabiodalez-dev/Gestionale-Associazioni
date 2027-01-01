<?php

namespace App\Console\Commands;

use App\Models\AttivitaAdmin;
use App\Models\RegolaConservazione;
use App\Services\Privacy\Conservazione;
use App\Support\OraItaliana;
use Illuminate\Console\Command;

/**
 * Ogni mese avvisa la segreteria se ci sono dati oltre il tempo scelto. Non
 * cancella nulla: lo decide una persona dopo aver visto l'elenco.
 */
class PrivacyControllaConservazione extends Command
{
    protected $signature = 'privacy:controlla-conservazione';

    protected $description = 'Avvisa la segreteria dei dati oltre il tempo di conservazione scelto';

    public function handle(Conservazione $conservazione): int
    {
        foreach (RegolaConservazione::query()->withoutGlobalScopes()->distinct()->pluck('associazione_id') as $associazioneId) {
            $totale = array_sum(array_column($conservazione->anteprima($associazioneId), 'totale'));
            if ($totale === 0) {
                continue;
            }
            AttivitaAdmin::query()->withoutGlobalScopes()->firstOrCreate(
                ['associazione_id' => $associazioneId, 'titolo' => 'Dati oltre il tempo di conservazione', 'stato' => AttivitaAdmin::STATO_APERTA],
                ['descrizione' => 'Rivedi l\'elenco in Registri privacy, Conservazione, e conferma la riduzione.', 'scadenza' => OraItaliana::giorno()->addDays(30)],
            );
            $this->info("{$associazioneId}: {$totale}");
        }

        return self::SUCCESS;
    }
}
