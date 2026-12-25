<?php

namespace App\Console\Commands;

use App\Services\Privacy\PreseVisione;
use Illuminate\Console\Command;

class PreseVisionePromemoria extends Command
{
    protected $signature = 'prese-visione:promemoria';

    protected $description = 'Ricorda dopo 30 giorni i testi da leggere a chi non ha confermato, se scelto all\'invio';

    public function handle(PreseVisione $prese): int
    {
        $this->info('Promemoria accodati: '.$prese->promemoria());

        return self::SUCCESS;
    }
}
