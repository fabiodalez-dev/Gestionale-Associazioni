<?php

namespace App\Console\Commands;

use App\Services\Esportazione\EsportaAssociazione;
use Illuminate\Console\Command;

class EsportazioniPulisci extends Command
{
    protected $signature = 'esportazioni:pulisci';

    protected $description = 'Cancella gli archivi completi scaduti o rimasti a metà';

    public function handle(EsportaAssociazione $servizio): int
    {
        $this->info('Archivi tolti: '.$servizio->pulisci());

        return self::SUCCESS;
    }
}
