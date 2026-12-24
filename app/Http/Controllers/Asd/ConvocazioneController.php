<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Models\Convocazione;
use App\Models\Squadra;
use App\Models\Utente;
use App\Services\Asd\Convocazioni;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Convocazioni dal gestionale. */
class ConvocazioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly Convocazioni $convocazioni) {}

    public function store(Request $request, Squadra $squadra): RedirectResponse
    {
        $this->authorize('update', $squadra);
        abort_unless($squadra->attiva, 404);

        return $this->torna($this->convocazioni->convoca($request, $squadra, $this->chi($request)), 'Convocazione mandata.');
    }

    public function show(Request $request, Convocazione $convocazione): View
    {
        $this->authorize('view', $convocazione);

        return view('asd.squadre.convocazione', $this->convocazioni->pagina($convocazione) + ['modifica' => $request->user()?->can('update', $convocazione) ?? false]);
    }

    public function update(Request $request, Convocazione $convocazione): RedirectResponse
    {
        $this->authorize('update', $convocazione);
        $this->convocazioni->aggiorna($request, $convocazione);

        return $this->torna($convocazione, 'Convocazione aggiornata.');
    }

    public function annulla(Convocazione $convocazione): RedirectResponse
    {
        $this->authorize('update', $convocazione);
        $this->convocazioni->annulla($convocazione);

        return $this->torna($convocazione, 'Convocazione annullata. Abbiamo avvisato i convocati.');
    }

    public function risultato(Request $request, Convocazione $convocazione): RedirectResponse
    {
        $this->authorize('update', $convocazione);
        $this->convocazioni->risultato($request, $convocazione);

        return $this->torna($convocazione, 'Risultato salvato.');
    }

    public function risposta(Request $request, Convocazione $convocazione, string $convocato): RedirectResponse
    {
        $this->authorize('update', $convocazione);
        $this->convocazioni->rispondi($request, $convocazione->convocati()->findOrFail($convocato), $this->chi($request));

        return $this->torna($convocazione, 'Risposta segnata.');
    }

    public function distinta(Convocazione $convocazione): Response
    {
        $this->authorize('view', $convocazione);

        return $this->convocazioni->distinta($convocazione);
    }

    private function chi(Request $request): string
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente->nome_completo;
    }

    private function torna(Convocazione $convocazione, string $messaggio): RedirectResponse
    {
        return redirect()->route('convocazioni.show', $convocazione)->with('success', $messaggio);
    }
}
