<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\AmbitoPlugin;
use App\Models\Associazione;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Services\Plugin\AmbitiPlugin;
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
    use ConfermaIdentita;

    private const GUIDA = 'https://github.com/fabiodalez-dev/Gestionale-Associazioni/blob/main/docs/PLUGIN.md';

    public function index(Request $request, CatalogoPlugin $catalogo, PermessiPlugin $permessi, AmbitiPlugin $ambiti): View
    {
        $this->superAdmin($request);
        $elenco = $catalogo->elenco();
        $limiti = array_map(fn (string $nome): ?AmbitoPlugin => $ambiti->limite($nome), array_combine(array_keys($elenco), array_keys($elenco)));

        return view('gestione-plugin.index', [
            'plugin' => $elenco,
            'ruoli' => RuoliAssociazione::RUOLI_STAFF,
            'assegnati' => array_map(fn (array $p): array => $p['manifesto'] === null ? [] : $permessi->ruoli($p['manifesto']), $elenco),
            'attivi' => (bool) config('plugin.attivi'),
            'piuAssociazioni' => Associazione::query()->count() > 1,
            'limiti' => $limiti,
            'comprese' => array_map(fn (AmbitoPlugin $l): array => $ambiti->associazioni($l->plugin)->pluck('nome')->all(), array_filter($limiti)),
            'tag' => TagAssociazione::query()->withCount('associazioni')->orderBy('nome')->get(),
            'associazioni' => Associazione::query()->orderBy('nome')->get(['id', 'nome']),
            'guida' => self::GUIDA,
        ]);
    }

    public function accendi(Request $request, string $nome, GestionePlugin $gestione): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $this->confermaPrivilegi($request, $utente);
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

    /** In quali associazioni vale: tutte, o quelle dei tag scelti più quelle scelte una per una. */
    public function ambito(Request $request, string $nome, CatalogoPlugin $catalogo, AmbitiPlugin $ambiti): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $plugin = $catalogo->elenco()[$nome]['manifesto'] ?? abort(404);
        $dati = $request->validateWithBag('ambito-'.$nome, [
            'ambito' => ['required', Rule::in(['tutte', 'alcune'])],
            'tag' => ['exclude_unless:ambito,alcune', 'required_without:associazioni', 'array', 'list'],
            'tag.*' => ['string', Rule::exists('tag_associazioni', 'id')],
            'associazioni' => ['exclude_unless:ambito,alcune', 'nullable', 'array', 'list'],
            'associazioni.*' => ['string', Rule::exists('associazioni', 'id')],
        ], ['tag.required_without' => 'Scegli almeno un tag o un\'associazione, oppure «Tutte le associazioni».']);

        if ($dati['ambito'] === 'tutte') {
            $ambiti->apriATutte($nome);
        } else {
            $ambiti->limita($nome, $dati['tag'] ?? [], $dati['associazioni'] ?? []);
        }
        activity('accessi')->causedBy($utente)->event('modificato')->withProperties([
            'plugin' => $nome,
            'ambito' => $dati['ambito'],
            'tag' => TagAssociazione::query()->whereKey($dati['tag'] ?? [])->orderBy('nome')->pluck('nome')->all(),
            'associazioni' => Associazione::query()->whereKey($dati['associazioni'] ?? [])->orderBy('nome')->pluck('nome')->all(),
        ])->log('Associazioni di un plugin cambiate');

        return $this->torna()->with('success', "Associazioni di «{$plugin->titolo}» salvate.");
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
