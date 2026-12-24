<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Esercizio;
use App\Models\Riunione;
use App\Models\Utente;
use App\Services\Economia\ChiusuraEsercizio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Chiusura e riapertura dell'esercizio, dalla pagina del rendiconto. */
class EsercizioController extends Controller
{
    public function __construct(private readonly ChiusuraEsercizio $chiusura) {}

    public function chiudi(Request $request): RedirectResponse
    {
        Gate::authorize('create', Esercizio::class);
        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        $dati = $request->validate([
            'anno' => ['required', 'integer', 'min:2000', 'max:2100'],
            'riunione_id' => ['nullable', 'uuid'],
        ]);
        if (filled($dati['riunione_id'] ?? null) && ! Riunione::query()->dopoEsercizio((int) $dati['anno'])->whereKey($dati['riunione_id'])->exists()) {
            throw ValidationException::withMessages(['riunione_id' => 'Scegli un\'assemblea svolta dopo la fine dell\'esercizio.']);
        }
        /** @var Utente $utente */
        $utente = $request->user();
        $this->chiusura->chiudi($associazione, (int) $dati['anno'], $dati['riunione_id'] ?? null, $utente);

        return redirect()->route('rendiconto-cassa.index', ['anno' => $dati['anno']])->with('success', 'Esercizio '.$dati['anno'].' chiuso.');
    }

    public function riapri(Request $request, Esercizio $esercizio): RedirectResponse
    {
        Gate::authorize('riapri', $esercizio);
        $motivo = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']])['motivo'];
        /** @var Utente $utente */
        $utente = $request->user();
        $this->chiusura->riapri($esercizio, $motivo, $utente);

        return redirect()->route('rendiconto-cassa.index', ['anno' => $esercizio->al->year])->with('success', 'Esercizio '.$esercizio->etichetta().' riaperto.');
    }
}
