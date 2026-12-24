<?php

namespace App\Http\Controllers\Iscrizioni;

use App\Http\Controllers\Controller;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Services\Iscrizioni\RicorsoIscrizioneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ricorso contro il rifiuto di una domanda: pagina pubblica dal link firmato
 * nell'email di rifiuto e azioni della segreteria.
 */
class RicorsoIscrizioneController extends Controller
{
    public function __construct(private readonly RicorsoIscrizioneService $ricorsi) {}

    public function show(string $richiesta): View
    {
        $richiesta = $this->daLink($richiesta);

        return view('iscrizioni.ricorso', ['richiesta' => $richiesta, 'associazione' => $richiesta->associazione, 'azione' => $richiesta->linkRicorso('iscrizione.ricorso.invia')]);
    }

    public function store(Request $request, string $richiesta): RedirectResponse
    {
        $richiesta = $this->daLink($richiesta);
        $dati = $request->validate(['motivi' => ['nullable', 'string', 'max:3000']]);
        $this->ricorsi->chiedi($richiesta, $dati['motivi'] ?? null);

        return redirect()->to((string) $richiesta->linkRicorso())->with('success', 'Ricorso inviato.');
    }

    public function odg(Request $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        Gate::authorize('gestisci', $richiesta);
        $dati = $request->validate(['riunione_id' => ['required', 'uuid']]);
        $riunione = Riunione::query()->findOrFail($dati['riunione_id']);
        Gate::authorize('update', $riunione);
        $this->ricorsi->inserisciInOdg($richiesta, $riunione);

        return back()->with('success', 'Ricorso inserito nell\'ordine del giorno.');
    }

    public function esito(Request $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        Gate::authorize('gestisci', $richiesta);
        $dati = $request->validate([
            'esito' => ['required', Rule::in([RichiestaIscrizione::RICORSO_ACCOLTO, RichiestaIscrizione::RICORSO_RESPINTO])],
            'data' => ['required', 'date', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
        ]);
        $this->ricorsi->decidi($richiesta, $dati['esito'], $dati['data']);

        return back()->with('success', 'Esito registrato e comunicato al richiedente.');
    }

    private function daLink(string $id): RichiestaIscrizione
    {
        $richiesta = RichiestaIscrizione::query()->withoutGlobalScopes()->with('associazione')->findOrFail($id);
        abort_if($richiesta->ricorso_entro === null, 404);

        return $richiesta;
    }
}
