<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Esercizio;
use App\Models\Riunione;
use App\Models\Utente;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\ChiusuraEsercizio;
use App\Support\OraItaliana;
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
        $calendario = CalendarioEsercizi::per($associazione);
        if (filled($dati['riunione_id'] ?? null) && ! Riunione::query()->dopoEsercizio($calendario->al((int) $dati['anno']))->whereKey($dati['riunione_id'])->exists()) {
            throw ValidationException::withMessages(['riunione_id' => 'Scegli un\'assemblea svolta dopo la fine dell\'esercizio.']);
        }
        /** @var Utente $utente */
        $utente = $request->user();
        $this->chiusura->chiudi($associazione, (int) $dati['anno'], $dati['riunione_id'] ?? null, $utente);

        return redirect()->route('rendiconto-cassa.index', ['anno' => $dati['anno']])->with('success', 'Esercizio '.$calendario->etichetta((int) $dati['anno']).' chiuso.');
    }

    /** Mese in cui comincia l'esercizio, e da quale esercizio vale. */
    public function periodo(Request $request): RedirectResponse
    {
        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        Gate::authorize('manageSettings', $associazione);
        $dati = $request->validate([
            'mese_inizio' => ['required', 'integer', 'between:1,12'],
            'dal_esercizio' => ['required', 'integer', 'min:0', 'max:'.(OraItaliana::oggi()->year + 2), fn (string $campo, mixed $valore, \Closure $errore) => (int) $valore > 0 && (int) $valore < 2000 ? $errore('Scegli un anno dal 2000 in poi.') : null],
        ], [], ['mese_inizio' => 'mese di inizio', 'dal_esercizio' => 'primo esercizio']);
        $calendario = $this->chiusura->cambiaPeriodo($associazione, (int) $dati['dal_esercizio'], (int) $dati['mese_inizio']);
        $primo = (int) $dati['dal_esercizio'] ?: $calendario->corrente();

        return redirect()->route('rendiconto-cassa.index', ['anno' => $primo])
            ->with('success', "Periodo salvato: l'esercizio {$calendario->etichetta($primo)} va {$calendario->periodo($primo)}.");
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
