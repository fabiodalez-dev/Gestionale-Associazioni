<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\RichiestaPrestito;
use App\Services\SpaziRisorse\PrestitiSoci;
use App\Settings\PrestitiSettings;
use App\Support\PerimetroSedi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Prestiti chiesti dai soci: coda, approvazione, consegna e impostazioni. Permessi: spazi.*, come i prestiti. */
class RichiestaPrestitoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly PrestitiSoci $prestiti) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', PrestitoAttrezzatura::class);
        $richieste = RichiestaPrestito::query()->with(['attrezzatura', 'socio'])->whereIn('stato', RichiestaPrestito::APERTE)->orderBy('created_at')->orderBy('id')->get();

        return view('spazi-risorse.prestiti.richieste', [
            'daRitirare' => $richieste->where('stato', RichiestaPrestito::APPROVATA),
            // Un gruppo per bene, con chi aspetta da più tempo per primo
            'inAttesa' => $richieste->where('stato', RichiestaPrestito::ATTESA)->filter(fn (RichiestaPrestito $r): bool => $r->attrezzatura !== null)->groupBy('attrezzatura_id')
                ->map(fn ($fila): array => ['bene' => $fila->first()->attrezzatura, 'liberi' => $this->prestiti->liberi($fila->first()->attrezzatura), 'fila' => $fila]),
            'impostazioni' => $this->associazione($request)->impostazioni(PrestitiSettings::class),
            'categorie' => Attrezzatura::categorieUsate(),
            'puoConfigurare' => $this->puoConfigurare($request),
        ]);
    }

    public function approva(Request $request, RichiestaPrestito $richiesta): RedirectResponse
    {
        $this->authorize('create', PrestitoAttrezzatura::class);

        return $this->esito('Pezzo tenuto da parte', $this->prestiti->approva($richiesta, $this->risposta($request)));
    }

    public function rifiuta(Request $request, RichiestaPrestito $richiesta): RedirectResponse
    {
        $this->authorize('create', PrestitoAttrezzatura::class);

        return $this->esito('Richiesta chiusa', $this->prestiti->rifiuta($richiesta, $this->risposta($request)));
    }

    public function consegna(RichiestaPrestito $richiesta): RedirectResponse
    {
        $this->authorize('create', PrestitoAttrezzatura::class);
        $prestito = $this->prestiti->consegna($richiesta);

        return redirect()->route('prestiti.richieste.index')->with('success', 'Consegnato: torna entro il '.$prestito->restituzione_prevista->format('d/m/Y').'.');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        abort_unless($this->puoConfigurare($request), 403);
        $dati = $request->validate([
            'attivi' => ['boolean'],
            'categorie' => ['array', 'required_if_accepted:attivi'],
            'categorie.*' => ['string', Rule::in(Attrezzatura::categorieUsate())],
            'giorni' => ['required', 'integer', 'between:1,365'],
            'massimo' => ['required', 'integer', 'between:1,50'],
            'proroghe' => ['required', 'integer', 'between:0,10'],
            'blocca_ritardo' => ['boolean'],
        ], ['categorie.required_if_accepted' => 'Scegli almeno una categoria da mostrare.']);
        $this->associazione($request)->impostazioni(PrestitiSettings::class)->aggiorna([
            'attivi' => $request->boolean('attivi'),
            'categorie' => $dati['categorie'] ?? [],
            'giorni' => $dati['giorni'],
            'massimo' => $dati['massimo'],
            'proroghe' => $dati['proroghe'],
            'blocca_ritardo' => $request->boolean('blocca_ritardo'),
        ]);

        return redirect()->route('prestiti.richieste.index')->with('success', 'Impostazioni salvate.');
    }

    private function esito(string $fatto, bool $avvisato): RedirectResponse
    {
        return redirect()->route('prestiti.richieste.index')->with('success', $fatto.($avvisato ? ': il socio riceve un\'email.' : '. Manca un indirizzo email che funziona: avvisa tu il socio.'));
    }

    private function risposta(Request $request): ?string
    {
        return $request->validate(['risposta' => ['nullable', 'string', 'max:500']])['risposta'] ?? null;
    }

    private function puoConfigurare(Request $request): bool
    {
        $utente = $request->user();

        return $utente !== null && ($utente->isSuperAdmin() || ($utente->can('spazi.update') && PerimetroSedi::sediDi($utente) === null));
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}
