<?php

namespace App\Console\Commands;

use App\Services\VolontariTurni\Abilitazioni;
use Illuminate\Console\Command;

class AbilitazioniPromemoria extends Command
{
    protected $signature = 'abilitazioni:promemoria';

    protected $description = 'Ricorda le abilitazioni che scadono tra 60 e tra 30 giorni';

    public function handle(Abilitazioni $abilitazioni): int
    {
        $this->info('Promemoria: '.$abilitazioni->promemoria());

        return self::SUCCESS;
    }
}
