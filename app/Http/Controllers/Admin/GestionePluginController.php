<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Plugin\CatalogoPlugin;
use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\PermessiPlugin;
use App\Services\Plugin\PluginNonValido;
use App\Support\RuoliAssociazione;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pagina «Plugin» (/gestione-plugin), solo per il super admin: un plugin
 * legge i dati di tutte le associazioni. I file si copiano sul server a mano,
 * dal browser non si carica codice.
 */
class GestionePluginController extends Controller
{
    private const GUIDA = 'https://github.com/fabiodalez-dev/Gestionale-Associazioni/blob/main/docs/PLUGIN.md';

    public function index(Request $request, CatalogoPlugin $catalogo, PermessiPlugin $permessi): View
    {
        $this->superAdmin($request);
        $elenco = $catalogo->elenco();

        return view('gestione-plugin.index', [
            'plugin' => $elenco,
            'ruoli' => RuoliAssociazione::RUOLI_STAFF,
            'assegnati' => array_map(fn (array $p): array => $p['manifesto'] === null ? [] : $permessi->ruoli($p['manifesto']), $elenco),
            'attivi' => (bool) config('plugin.attivi'),
            'piuAssociazioni' => Associazione::query()->count() > 1,
            'guida' => self::GUIDA,
        ]);
    }

    public function accendi(Request $request, string $nome, GestionePlugin $gestione): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        try {
            $plugin = $gestione->accendi($nome);
        } catch (PluginNonValido $e) {
            return $this->torna()->with('error', $e->getMessage());
        }
        activity('accessi')->causedBy($utente)->event('acceso')->withProperties(['plugin' => $nome, 'versione' => $plugin->versione])->log('Plugin acceso');

        return $this->torna()->with('success', "«{$plugin->titolo}» è acceso.");
    }

    /** Anche un plugin rotto o con la cartella sparita. */
    public function spegni(Request $request, string $nome, CatalogoPlugin $catalogo, GestionePlugin $gestione): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        abort_unless(isset($catalogo->elenco()[$nome]), 404);
        try {
            $gestione->spegni($nome);
        } catch (PluginNonValido $e) {
            return $this->torna()->with('error', $e->getMessage());
        }
        activity('accessi')->causedBy($utente)->event('spento')->withProperties(['plugin' => $nome])->log('Plugin spento');

        return $this->torna()->with('success', 'Plugin spento. I suoi dati restano.');
    }

    public function permessi(Request $request, string $nome, CatalogoPlugin $catalogo, PermessiPlugin $permessi): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $plugin = $catalogo->elenco()[$nome]['manifesto'] ?? abort(404);
        $dati = $request->validate([
            'ruoli' => ['nullable', 'array:'.implode(',', array_keys($plugin->permessi))],
            'ruoli.*' => ['array'],
            'ruoli.*.*' => ['string', Rule::in(array_keys(RuoliAssociazione::RUOLI_STAFF))],
        ]);
        $permessi->assegna($plugin, $dati['ruoli'] ?? []);
        activity('accessi')->causedBy($utente)->event('modificato')->withProperties(['plugin' => $nome, 'ruoli' => $dati['ruoli'] ?? []])->log('Permessi di un plugin cambiati');

        return $this->torna()->with('success', "Permessi di «{$plugin->titolo}» salvati.");
    }

    private function torna(): RedirectResponse
    {
        return redirect()->route('gestione-plugin.index');
    }

    private function superAdmin(Request $request): Utente
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $utente->isSuperAdmin(), 403);

        return $utente;
    }
}
