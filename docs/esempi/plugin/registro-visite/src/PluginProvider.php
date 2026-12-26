<?php

namespace Plugin\RegistroVisite;

use App\Plugin\Agganci;
use Illuminate\Support\ServiceProvider;

class PluginProvider extends ServiceProvider
{
    public function boot(Agganci $agganci): void
    {
        $agganci->voceMenu('Visite', 'plugin.registro-visite.index', 'plugin.registro-visite.apri', 'bi-door-open');
        $agganci->azioneSocio('Visite', 'plugin.registro-visite.socio', 'plugin.registro-visite.apri', 'bi-door-open');
        $agganci->azioneElencoSoci('Segna una visita oggi', 'plugin.registro-visite.segna', 'plugin.registro-visite.apri', 'bi-door-open');
        $agganci->sezioneImpostazioni('Registro delle visite', 'plugin.registro-visite.impostazioni', 'plugin.registro-visite.impostazioni');
    }
}
