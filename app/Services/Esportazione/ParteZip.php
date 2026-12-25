<?php

namespace App\Services\Esportazione;

use Closure;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Uno degli ZIP in cui si divide un archivio preparato in coda. I file si
 * leggono da un elenco su disco, una riga JSON per file, così la memoria non
 * cresce con il numero degli allegati.
 */
class ParteZip
{
    /** Byte di file in ogni ZIP. */
    private const BYTE_PER_PARTE = 300 * 1024 * 1024;

    /**
     * @param  string  $elenco  righe {disco, percorso, nome}; senza nome il file finisce sotto file/
     * @param  int  $da  file già messi nelle parti prima
     * @param  Closure(ZipArchive): void  $testa  aggiunge i file fissi, solo nella prima parte
     * @return array{nome: string, byte: int, file: int}
     */
    public function crea(string $cartella, string $elenco, int $numero, int $da, Closure $testa): array
    {
        $nome = "parte-{$numero}.zip";
        $percorso = $cartella.'/'.$nome;
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP dell\'archivio.');
        }
        if ($numero === 1) {
            $testa($zip);
        }

        $righe = fopen($elenco, 'r');
        if ($righe === false) {
            throw new RuntimeException('Elenco dei file dell\'archivio non trovato.');
        }
        $byte = $messi = 0;
        for ($i = 0; ($riga = fgets($righe)) !== false && $byte < self::BYTE_PER_PARTE; $i++) {
            if ($i < $da) {
                continue;
            }
            $file = json_decode($riga, true, flags: JSON_THROW_ON_ERROR);
            $disco = Storage::disk($file['disco']);
            // Eliminato mentre l'archivio si preparava
            if ($disco->exists($file['percorso'])) {
                $dentro = $file['nome'] ?? 'file/'.$file['disco'].'/'.$file['percorso'];
                $zip->addFile($disco->path($file['percorso']), $dentro);
                // Foto e PDF sono già compressi
                $zip->setCompressionName($dentro, ZipArchive::CM_STORE);
                $byte += $disco->size($file['percorso']);
            }
            $messi++;
        }
        fclose($righe);
        if (! $zip->close()) {
            throw new RuntimeException('Impossibile chiudere lo ZIP dell\'archivio: controlla lo spazio su disco.');
        }

        return ['nome' => $nome, 'byte' => (int) filesize($percorso), 'file' => $messi];
    }
}
