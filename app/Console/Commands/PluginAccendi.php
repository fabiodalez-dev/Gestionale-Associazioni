<?php

namespace App\Console\Commands;

use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\PluginNonValido;
use Illuminate\Console\Command;

class PluginAccendi extends Command
{
    protected $signature = 'plugin:accendi {nome : Cartella del plugin}';

    protected $description = 'Prova un plugin e, se funziona, lo accende';

    public function handle(GestionePlugin $gestione): int
    {
        try {
            $plugin = $gestione->accendi((string) $this->argument('nome'));
        } catch (PluginNonValido $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("«{$plugin->titolo}» {$plugin->versione} è acceso.");

        return self::SUCCESS;
    }
}
