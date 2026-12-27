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
 * @api usata dai plugin e dalle viste: sidebar, scheda ed elenco dei soci, elenco degli eventi, configurazioni
 */
class Agganci
{
    public const MENU = 'menu';

    public const SCHEDA_SOCIO = 'scheda';

    public const ELENCO_SOCI = 'elenco';

    public const EVENTO = 'evento';

    public const IMPOSTAZIONI = 'impostazioni';

    /** Che cosa deve contenere l'indirizzo della pagina; gli altri punti non hanno parametri. */
    private const PARAMETRI = [self::SCHEDA_SOCIO => ['socio'], self::EVENTO => ['evento']];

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

    /** Un pulsante fra le azioni di ogni evento, nell'elenco: una pagina GET il cui indirizzo contiene {evento}. */
    public function azioneEvento(string $titolo, string $rotta, string $permesso, string $icona = 'bi-puzzle'): void
    {
        $this->aggiungi(self::EVENTO, $titolo, $rotta, $permesso, $icona);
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
        return $this->perOgni($punto, [$parametri])[0];
    }

    /**
     * Come visibili(), per tutte le righe di un elenco: permesso e
     * associazione si controllano una volta sola, cambia l'indirizzo.
     *
     * @template TChiave of array-key
     *
     * @param  array<TChiave, array<string, string>>  $righe  parametri di ogni riga
     * @return array<TChiave, list<array{titolo: string, url: string, icona: string, attiva: bool}>>
     */
    public function perOgni(string $punto, array $righe): array
    {
        $visibili = array_map(fn (): array => [], $righe);
        $utente = auth()->user();
        if (! $utente instanceof Utente || $righe === []) {
            return $visibili;
        }
        foreach ($this->voci[$punto] ?? [] as $voce) {
            try {
                if (Route::has($voce['rotta']) && ($voce['plugin'] === null || app(AmbitiPlugin::class)->valePer($voce['plugin'], $utente)) && $utente->can($voce['permesso'])) {
                    $indirizzi = array_map(fn (array $parametri): string => route($voce['rotta'], $parametri), $righe);
                    foreach ($indirizzi as $chiave => $url) {
                        $visibili[$chiave][] = ['titolo' => $voce['titolo'], 'url' => $url, 'icona' => $voce['icona'], 'attiva' => request()->routeIs($voce['rotta'])];
                    }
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
                $parametri = self::PARAMETRI[$punto] ?? [];
                if ($rotta === null) {
                    $errori[] = "«{$voce['titolo']}» porta a {$voce['rotta']}, che non esiste.";
                } elseif (! in_array($metodo, $rotta->methods(), true) || $rotta->parameterNames() !== $parametri) {
                    $errori[] = "«{$voce['titolo']}» deve portare a una pagina {$metodo} ".($parametri === [] ? 'senza parametri' : 'con il solo parametro {'.$parametri[0].'}').'.';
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
