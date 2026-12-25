<?php

namespace App\Console\Commands;

use App\Services\Economia\MovimentiRicorrenti;
use Illuminate\Console\Command;

class MovimentiRicorrentiPrepara extends Command
{
    protected $signature = 'movimenti:ricorrenti';

    protected $description = 'Prepara i movimenti ricorrenti arrivati alla data e registra quelli automatici';

    public function handle(MovimentiRicorrenti $ricorrenti): int
    {
        $esito = $ricorrenti->prepara();
        $this->info("Da registrare: {$esito['proposte']}, di cui registrati da soli: {$esito['registrate']}");

        return self::SUCCESS;
    }
}
