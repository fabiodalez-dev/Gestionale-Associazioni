<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\AffiliazioneSportivaRequest;
use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

/**
 * Affiliazioni sportive (FSN, DSA, EPS) dalla configurazione "Modalità
 * ASD/SSD" (issue #83). Solo chi gestisce le configurazioni
 * (AssociazionePolicy::manageSettings). Eliminare un'affiliazione non
 * tocca i tesseramenti: tengono il nome dell'ente copiato.
 */
class AffiliazioneController extends Controller
{
    use AuthorizesRequests;

    public function store(AffiliazioneSportivaRequest $request): RedirectResponse
    {
        AffiliazioneSportiva::query()->create($this->dati($request) + [
            'associazione_id' => session('associazione_id'),
        ]);

        return $this->indietro('Affiliazione aggiunta.');
    }

    public function update(AffiliazioneSportivaRequest $request, AffiliazioneSportiva $affiliazione): RedirectResponse
    {
        $affiliazione->update($this->dati($request));

        return $this->indietro('Affiliazione aggiornata.');
    }

    public function destroy(AffiliazioneSportiva $affiliazione): RedirectResponse
    {
        $associazione = Associazione::query()->findOrFail(session('associazione_id'));
        $this->authorize('manageSettings', $associazione);

        $affiliazione->delete();

        return $this->indietro('Affiliazione eliminata: i tesseramenti già registrati conservano il nome dell\'ente.');
    }

    /**
     * @return array<string, mixed>
     */
    private function dati(AffiliazioneSportivaRequest $request): array
    {
        return [
            'tipo' => $request->validated('tipo'),
            'nome' => trim((string) $request->validated('nome')),
            'sigla' => $request->validated('sigla'),
            'codice_affiliazione' => $request->validated('codice_affiliazione'),
            'attiva' => $request->boolean('attiva'),
        ];
    }

    private function indietro(string $messaggio): RedirectResponse
    {
        return redirect()->route('configurazioni.index', ['section' => 'asd'])
            ->with('success', $messaggio)
            ->withFragment('affiliazioni');
    }
}
