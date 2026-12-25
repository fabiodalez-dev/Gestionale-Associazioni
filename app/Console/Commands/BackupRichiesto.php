<?php

namespace App\Console\Commands;

use App\Services\Backup\RegistroBackup;
use Illuminate\Console\Command;

class BackupRichiesto extends Command
{
    protected $signature = 'backup:richiesto';

    protected $description = 'Esegue il backup chiesto dalla pagina Backup';

    public function handle(RegistroBackup $registro): int
    {
        $registro->eseguiRichiesto();

        return self::SUCCESS;
    }
}
