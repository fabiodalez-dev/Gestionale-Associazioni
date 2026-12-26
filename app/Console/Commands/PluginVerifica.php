<?php

namespace App\Console\Commands;

use App\Services\Plugin\GestionePlugin;
use Illuminate\Console\Command;

/** Dopo un aggiornamento del gestionale o di un plugin; se niente è cambiato non fa nulla. */
class PluginVerifica extends Command
{
    protected $signature = 'plugin:verifica';

    protected $description = 'Riprova i plugin accesi dopo un aggiornamento e spegne quelli che non funzionano';

    public function handle(GestionePlugin $gestione): int
    {
        foreach ($gestione->verifica() as $nome => $motivo) {
            $motivo === null ? $this->info("«{$nome}» funziona.") : $this->warn("«{$nome}» non riparte: {$motivo}");
        }

        // Un plugin spento è un esito previsto, non un errore del comando
        return self::SUCCESS;
    }
}
