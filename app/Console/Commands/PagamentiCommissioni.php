<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Services\Economia\AccreditiOnline;
use Illuminate\Console\Command;

/** Registra le commissioni dei pagamenti online per chi le ha accese. */
class PagamentiCommissioni extends Command
{
    protected $signature = 'pagamenti:commissioni';

    protected $description = 'Legge dai gateway le commissioni dei pagamenti online e le registra in prima nota';

    public function handle(AccreditiOnline $accrediti): int
    {
        $lette = 0;
        foreach (Associazione::query()->lazyById(50) as $associazione) {
            try {
                $accrediti->raccogli($associazione);
                $lette += $accrediti->leggi($associazione);
            } catch (\Throwable $e) {
                // Un'associazione non riuscita non ferma le altre
                report($e);
            }
        }
        $this->info('Commissioni registrate: '.$lette);

        return self::SUCCESS;
    }
}
