<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\ChiusuraRequest;
use App\Models\Chiusura;
use App\Models\Sede;
use App\Support\FestivitaItaliane;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Calendario chiusure (#34): giorni o periodi di chiusura dell'associazione
 * o di una sede, una volta o ogni anno, sospendibili senza cancellarli. Le
 * festività nazionali sono calcolate (FestivitaItaliane) e la pagina le
 * mostra in sola lettura.
 *
 * Isolamento: global scope di tenant e di sede; un id altrui dà 404.
 */
class ChiusuraController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Chiusura::class);

        $anno = (int) $request->query('anno', (string) OraItaliana::oggi()->year);
        if ($anno < 1900 || $anno > 2200) {
            $anno = OraItaliana::oggi()->year;
        }

        $editChiusura = $request->filled('edit')
            ? Chiusura::query()->find($request->query('edit'))
            : null;
        // Una chiusura visibile ma non modificabile (di tutta l'associazione,
        // per un utente limitato a delle sedi) non apre il form: il salvataggio
        // finirebbe in 403
        if ($editChiusura !== null && $request->user()?->cannot('update', $editChiusura)) {
            $editChiusura = null;
        }

        return view('struttura.chiusure.index', [
            'chiusure' => Chiusura::query()->with('sede')->orderByDesc('annuale')->orderBy('dal')->get(),
            'festivita' => FestivitaItaliane::del($anno),
            'anno' => $anno,
            'sedi' => Sede::query()->orderBy('nome')->get(),
            'editChiusura' => $editChiusura,
        ]);
    }

    public function store(ChiusuraRequest $request): RedirectResponse
    {
        $this->authorize('create', Chiusura::class);

        Chiusura::create($request->validated());

        return $this->torna('Chiusura aggiunta.');
    }

    public function update(ChiusuraRequest $request, Chiusura $chiusura): RedirectResponse
    {
        $this->authorize('update', $chiusura);

        $chiusura->update($request->validated());

        return $this->torna('Chiusura aggiornata.');
    }

    /** Sospende o riattiva: la chiusura resta in elenco ma non chiude nessun giorno. */
    public function sospendi(Chiusura $chiusura): RedirectResponse
    {
        $this->authorize('update', $chiusura);

        $chiusura->update(['sospesa' => ! $chiusura->sospesa]);

        return $this->torna($chiusura->sospesa
            ? 'Chiusura sospesa: resta in elenco ma non chiude più nessun giorno.'
            : 'Chiusura riattivata.');
    }

    public function destroy(Chiusura $chiusura): RedirectResponse
    {
        $this->authorize('delete', $chiusura);

        $chiusura->delete();

        return $this->torna('Chiusura eliminata.');
    }

    private function torna(string $messaggio): RedirectResponse
    {
        return redirect()->route('chiusure.index')->with('success', $messaggio);
    }
}
