<?php

namespace App\Health;

use App\Services\Plugin\CatalogoPlugin;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/** Plugin spenti dal gestionale per un errore, o fermi in attesa della verifica. */
class PluginCheck extends Check
{
    public function run(): Result
    {
        $elenco = app(CatalogoPlugin::class)->elenco();
        $stati = array_column($elenco, 'stato');
        // Anche quelli accesi con la cartella sparita o illeggibile
        $fermi = count(array_filter($elenco, fn (array $p): bool => $p['stato'] === 'fermato' || ($p['acceso'] && $p['stato'] !== 'acceso')));
        $accesi = count(array_keys($stati, 'acceso', true));

        return $fermi > 0
            ? Result::make()->shortSummary("{$fermi} fermi")->warning("Plugin fermati per un errore o da verificare: {$fermi}. Il motivo è in php artisan plugin:elenco.")
            : Result::make()->shortSummary("{$accesi} accesi")->ok();
    }
}
