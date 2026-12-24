<?php

namespace App\Console\Commands;

use App\Services\Asd\SchedeMinori;
use Illuminate\Console\Command;

class MinoriCancellaSchede extends Command
{
    protected $signature = 'minori:cancella-schede';

    protected $description = 'Cancella le schede dei minori che non servono più e le entrate e uscite più vecchie di un anno';

    public function handle(SchedeMinori $schede): int
    {
        $this->info('Schede cancellate: '.$schede->cancellaVecchie());

        return self::SUCCESS;
    }
}
