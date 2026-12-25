<?php

namespace App\Console\Commands;

use App\Services\Prenotazioni\RimborsiOnline;
use Illuminate\Console\Command;

/** Rilegge dai gateway i rimborsi online non ancora conclusi. Non ne chiede di nuovi. */
class RimborsiControlla extends Command
{
    protected $signature = 'rimborsi:controlla';

    protected $description = 'Controlla dai gateway come sono finiti i rimborsi online in sospeso';

    public function handle(RimborsiOnline $rimborsi): int
    {
        $this->info('Rimborsi conclusi: '.$rimborsi->controllaAperti());

        return self::SUCCESS;
    }
}
