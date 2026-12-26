<?php

namespace App\Plugin;

use App\Models\Utente;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\CaricaPlugin;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * I punti del gestionale a cui un plugin può aggiungersi, dal boot() del suo
 * PluginProvider. Con SociScelti è la parte stabile: il resto del programma
 * può cambiare a ogni versione, questi metodi no.
 *
 * Ogni voce porta a una pagina del plugin, per nome della rotta, e compare
 * solo a chi ha il permesso, nelle associazioni in cui il plugin vale.
 *
 * @api usata dai plugin e dalle viste: sidebar, scheda ed elenco dei soci, configurazioni
 */
class Agganci
{
    public const MENU = 'menu';

    public const SCHEDA_SOCIO = 'scheda';

    public const ELENCO_SOCI = 'elenco';

    public const IMPOSTAZIONI = 'impostazioni';

    /** @var array<string, list<array{titolo: string, rotta: string, permesso: string, icona: string, plugin: string|null}>> */
    private array $voci = [];

    /** Una voce nel menu laterale, nel gruppo «Plugin». */
    public function voceMenu(string $titolo, string $rotta, string $permesso, string $icona = 'bi-puzzle'): void
    {
        $this->aggiungi(self::MENU, $titolo, $rotta, $permesso, $icona);
    }

    /** Un pulsante nella scheda del socio: una pagina GET il cui indirizzo contiene {socio}. */
    public function azioneSocio(string $titolo, string $rotta, string $permesso, string $icona = 'bi-puzzle'): void
    {
        $this->aggiungi(self::SCHEDA_SOCIO, $titolo, $rotta, $permesso, $icona);
    }

    /** Un pulsante nell'elenco dei soci: una pagina POST, che legge le persone scelte con SociScelti. */
    public function azioneElencoSoci(string $titolo, string $rotta, string $permesso, string $icona = 'bi-puzzle'): void
    {
        $this->aggiungi(self::ELENCO_SOCI, $titolo, $rotta, $permesso, $icona);
    }

    /** Una voce in «Altre configurazioni», nelle impostazioni dell'associazione. */
    public function sezioneImpostazioni(string $titolo, string $rotta, string $permesso): void
    {
        $this->aggiungi(self::IMPOSTAZIONI, $titolo, $rotta, $permesso, 'bi-puzzle');
    }

    /**
     * Le voci da mostrare a chi sta guardando. Una sbagliata si salta: la
     * pagina del gestionale si apre lo stesso.
     *
     * @param  array<string, string>  $parametri
     * @return list<array{titolo: string, url: string, icona: string, attiva: bool}>
     */
    public function visibili(string $punto, array $parametri = []): array
    {
        $visibili = [];
        $utente = auth()->user();
        if (! $utente instanceof Utente) {
            return [];
        }
        foreach ($this->voci[$punto] ?? [] as $voce) {
            try {
                if (Route::has($voce['rotta']) && ($voce['plugin'] === null || app(AmbitiPlugin::class)->valePer($voce['plugin'], $utente)) && $utente->can($voce['permesso'])) {
                    $visibili[] = ['titolo' => $voce['titolo'], 'url' => route($voce['rotta'], $parametri), 'icona' => $voce['icona'], 'attiva' => request()->routeIs($voce['rotta'])];
                }
            } catch (Throwable $e) {
                Log::warning("Voce di un plugin saltata: {$voce['titolo']}", ['errore' => $e->getMessage()]);
            }
        }

        return $visibili;
    }

    /**
     * Per la prova di avvio: ogni voce deve portare a una pagina che esiste.
     *
     * @return list<string> che cosa non va
     */
    public function errori(): array
    {
        $errori = [];
        foreach ($this->voci as $punto => $voci) {
            foreach ($voci as $voce) {
                $rotta = Route::getRoutes()->getByName($voce['rotta']);
                $metodo = $punto === self::ELENCO_SOCI ? 'POST' : 'GET';
                $parametri = $punto === self::SCHEDA_SOCIO ? ['socio'] : [];
                if ($rotta === null) {
                    $errori[] = "«{$voce['titolo']}» porta a {$voce['rotta']}, che non esiste.";
                } elseif (! in_array($metodo, $rotta->methods(), true) || $rotta->parameterNames() !== $parametri) {
                    $errori[] = "«{$voce['titolo']}» deve portare a una pagina {$metodo} ".($parametri === [] ? 'senza parametri' : 'con il solo parametro {socio}').'.';
                }
            }
        }

        return $errori;
    }

    private function aggiungi(string $punto, string $titolo, string $rotta, string $permesso, string $icona): void
    {
        // Di chi la aggiunge, anche se porta a una pagina del gestionale
        $plugin = app(CaricaPlugin::class)->inAvvio() ?? AmbitiPlugin::pluginDi($rotta);
        $this->voci[$punto][] = compact('titolo', 'rotta', 'permesso', 'icona', 'plugin');
    }
}
