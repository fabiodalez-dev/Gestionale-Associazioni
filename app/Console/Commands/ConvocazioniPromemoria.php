<?php

namespace App\Console\Commands;

use App\Services\Asd\Convocazioni;
use Illuminate\Console\Command;

class ConvocazioniPromemoria extends Command
{
    protected $signature = 'convocazioni:promemoria';

    protected $description = 'Ricorda la convocazione a chi non ha ancora risposto';

    public function handle(Convocazioni $convocazioni): int
    {
        $this->info('Promemoria: '.$convocazioni->promemoria());

        return self::SUCCESS;
    }
}
