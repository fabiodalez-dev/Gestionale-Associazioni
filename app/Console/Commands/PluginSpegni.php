<?php

namespace App\Console\Commands;

use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\StatoPlugin;
use Illuminate\Console\Command;

/** Funziona anche con un plugin rotto o cancellato: guarda solo il file di stato. */
class PluginSpegni extends Command
{
    protected $signature = 'plugin:spegni {nome : Cartella del plugin}';

    protected $description = 'Spegne un plugin; i suoi dati restano';

    public function handle(GestionePlugin $gestione, StatoPlugin $stato): int
    {
        $nome = (string) $this->argument('nome');
        if (! isset($stato->accesi()[$nome])) {
            $this->warn("«{$nome}» non è acceso.");

            return self::FAILURE;
        }
        $gestione->spegni($nome);
        $this->info("«{$nome}» è spento.");

        return self::SUCCESS;
    }
}
