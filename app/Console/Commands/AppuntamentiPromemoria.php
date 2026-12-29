<?php

namespace App\Console\Commands;

use App\Services\Segreteria\AppuntamentiSegreteria;
use Illuminate\Console\Command;

/** Il giorno prima ricorda ai soci l'appuntamento con la segreteria. */
class AppuntamentiPromemoria extends Command
{
    protected $signature = 'appuntamenti:promemoria';

    protected $description = 'Ricorda per email gli appuntamenti di domani con la segreteria';

    public function handle(AppuntamentiSegreteria $appuntamenti): int
    {
        $this->info('Promemoria appuntamenti inviati: '.$appuntamenti->ricordaDomani());

        return self::SUCCESS;
    }
}
