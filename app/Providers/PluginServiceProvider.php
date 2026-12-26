<?php

namespace App\Providers;

use App\Plugin\Agganci;
use App\Services\Plugin\CaricaPlugin;
use Illuminate\Support\ServiceProvider;

/** Per ultimo: i plugin si caricano quando il gestionale è già avviato. */
class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CaricaPlugin::class);
        $this->app->singleton(Agganci::class);
        $this->app->booted(fn () => $this->app->make(CaricaPlugin::class)->carica());
    }
}
