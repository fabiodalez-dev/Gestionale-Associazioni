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
        $stati = array_column(app(CatalogoPlugin::class)->elenco(), 'stato');
        $fermi = count(array_intersect($stati, ['fermato', 'da verificare']));
        $accesi = count(array_keys($stati, 'acceso', true));

        return $fermi > 0
            ? Result::make()->shortSummary("{$fermi} fermi")->warning("Plugin fermati per un errore o da verificare: {$fermi}. Il motivo è in php artisan plugin:elenco.")
            : Result::make()->shortSummary("{$accesi} accesi")->ok();
    }
}
