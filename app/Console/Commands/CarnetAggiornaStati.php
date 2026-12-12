<?php

namespace App\Console\Commands;

use App\Services\Asd\CarnetService;
use Illuminate\Console\Command;

/**
 * Carnet scaduti (modalità ASD/SSD, issue #83): ogni mattina alle 6:30 i
 * carnet attivi con la scadenza passata diventano "scaduti", su tutti i
 * tenant. Lo scalo al check-in controlla comunque la scadenza: il comando
 * tiene allineati elenchi e filtri.
 */
class CarnetAggiornaStati extends Command
{
    protected $signature = 'carnet:aggiorna-stati';

    protected $description = 'Segna come scaduti i carnet con la data di scadenza passata';

    public function handle(CarnetService $carnet): int
    {
        $scaduti = $carnet->aggiornaStati();

        $this->info($scaduti === 1 ? '1 carnet scaduto.' : "{$scaduti} carnet scaduti.");

        return self::SUCCESS;
    }
}
