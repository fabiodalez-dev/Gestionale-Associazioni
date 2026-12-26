<?php

namespace App\Console\Commands;

use App\Services\Plugin\CatalogoPlugin;
use Illuminate\Console\Command;

class PluginElenco extends Command
{
    protected $signature = 'plugin:elenco';

    protected $description = 'Elenca i plugin installati e dice quali sono accesi';

    public function handle(CatalogoPlugin $catalogo): int
    {
        $elenco = $catalogo->elenco();
        if ($elenco === []) {
            $this->info('Nessun plugin installato in '.config('plugin.percorso').'.');

            return self::SUCCESS;
        }
        $this->table(['Plugin', 'Versione', 'Stato', 'Motivo'], array_map(
            fn (string $nome, array $p): array => [$nome, $p['manifesto']->versione ?? '—', $p['stato'], $p['motivo'] ?? ''],
            array_keys($elenco), $elenco,
        ));

        return self::SUCCESS;
    }
}
