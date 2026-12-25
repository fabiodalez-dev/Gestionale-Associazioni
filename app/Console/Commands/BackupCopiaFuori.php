<?php

namespace App\Console\Commands;

use App\Services\Backup\FuoriServer\CopiaFuoriServer;
use Illuminate\Console\Command;

class BackupCopiaFuori extends Command
{
    protected $signature = 'backup:copia-fuori';

    protected $description = 'Copia sullo spazio esterno i backup in attesa';

    public function handle(CopiaFuoriServer $copia): int
    {
        $copia->esegui();

        return self::SUCCESS;
    }
}
