<?php

namespace App\Services\Backup\FuoriServer;

/** Il poco che serve di uno spazio remoto. Ogni errore è un'eccezione. */
interface SpazioEsterno
{
    /** @param  resource  $flusso */
    public function scrivi(string $nome, $flusso): void;

    /** @return array<string, int> nome del file => byte */
    public function elenco(): array;

    public function elimina(string $nome): void;
}
