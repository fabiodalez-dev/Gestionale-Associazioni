<?php

namespace App\Console\Commands;

use App\Services\EventiVita\PassaggiAuto;
use Illuminate\Console\Command;

/** Cancella i passaggi in auto, con i telefoni, una settimana dopo l'evento. */
class PassaggiPulisci extends Command
{
    protected $signature = 'passaggi:pulisci';

    protected $description = 'Cancella i passaggi in auto degli eventi finiti da una settimana';

    public function handle(PassaggiAuto $passaggi): int
    {
        $this->info('Passaggi cancellati: '.$passaggi->pulisci());

        return self::SUCCESS;
    }
}
