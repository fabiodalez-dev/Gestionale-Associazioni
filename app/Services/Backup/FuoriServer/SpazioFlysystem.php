<?php

namespace App\Services\Backup\FuoriServer;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;

/** FTP e S3, con gli adattatori di Flysystem. */
class SpazioFlysystem implements SpazioEsterno
{
    public function __construct(private readonly FilesystemOperator $disco, private readonly string $cartella) {}

    public function scrivi(string $nome, $flusso): void
    {
        $this->disco->writeStream($this->cartella.'/'.$nome, $flusso);
    }

    public function elenco(): array
    {
        $file = [];
        foreach ($this->disco->listContents($this->cartella) as $voce) {
            if ($voce instanceof FileAttributes) {
                $file[basename($voce->path())] = $voce->fileSize() ?? $this->disco->fileSize($voce->path());
            }
        }

        return $file;
    }

    public function elimina(string $nome): void
    {
        $this->disco->delete($this->cartella.'/'.$nome);
    }
}
