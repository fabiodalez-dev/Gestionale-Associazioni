<?php

namespace App\Services\Backup;

use App\Services\Update\DumpDatabasePhp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Throwable;

/**
 * Molti hosting condivisi non hanno mysqldump o vietano di lanciare programmi:
 * senza questo ripiego lì ogni backup fallirebbe. Il file lo scrive allora PHP.
 */
trait DumpDiRiserva
{
    public function dumpToFile(string $dumpFile): void
    {
        try {
            parent::dumpToFile($dumpFile);
        } catch (Throwable $e) {
            // Il dump in PHP legge la connessione dell'app e scrive un file gzip: per altro resta l'errore vero
            if (! $this->compressor instanceof GzipCompressor || $this->dbName !== DB::connection()->getDatabaseName()) {
                throw $e;
            }
            Log::warning('Backup: mysqldump non utilizzabile, uso il dump in PHP', ['error' => $e->getMessage()]);
            app(DumpDatabasePhp::class)->dump($dumpFile);
        }
    }
}
