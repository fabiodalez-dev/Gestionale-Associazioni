<?php

namespace App\Console\Commands;

use App\Services\Integrita\IntegritaService;
use Illuminate\Console\Command;

/**
 * Controllo notturno dell'integrità dei dati (issue #67): solo rilevazione,
 * per tutte le associazioni. Il riepilogo resta in cache e lo legge il check
 * di salute; le riparazioni si fanno dalla pagina Integrità dei dati.
 */
class IntegritaVerifica extends Command
{
    protected $signature = 'integrita:verifica';

    protected $description = 'Rileva le anomalie nei dati di tutte le associazioni e salva il riepilogo';

    public function handle(IntegritaService $integrita): int
    {
        $riepilogo = $integrita->salvaRiepilogo();

        if ($riepilogo['totale'] === 0) {
            $this->info('Nessuna anomalia nei dati.');

            return self::SUCCESS;
        }

        $this->warn("{$riepilogo['totale']} anomalie nei dati:");
        foreach ($riepilogo['associazioni'] as $associazione => $conteggi) {
            foreach (array_filter($conteggi) as $codice => $numero) {
                $this->line("  {$associazione} · {$codice}: {$numero}");
            }
        }

        return self::SUCCESS;
    }
}
