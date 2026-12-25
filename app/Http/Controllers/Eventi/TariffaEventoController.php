<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Models\Evento;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Tariffe ed extra di un evento. */
class TariffaEventoController extends Controller
{
    public function index(Evento $evento): View
    {
        Gate::authorize('update', $evento);

        return view('eventi.tariffe', [
            'evento' => $evento,
            'tariffe' => $evento->tariffe()->orderBy('extra')->orderByDesc('attiva')->orderByDesc('prezzo')->get(),
            'altreDate' => $evento->serie_id === null ? 0 : $this->altreDate($evento)->count(),
        ]);
    }

    public function store(Request $request, Evento $evento): RedirectResponse
    {
        Gate::authorize('update', $evento);
        $evento->tariffe()->create($this->dati($request) + ['associazione_id' => $evento->associazione_id, 'extra' => $request->boolean('extra')]);

        return redirect()->route('eventi.tariffe.index', $evento)->with('success', 'Tariffa aggiunta.');
    }

    public function update(Request $request, Evento $evento, string $tariffa): RedirectResponse
    {
        Gate::authorize('update', $evento);
        $evento->tariffe()->findOrFail($tariffa)->update($this->dati($request) + ['attiva' => $request->boolean('attiva')]);

        return redirect()->route('eventi.tariffe.index', $evento)->with('success', 'Tariffa aggiornata. Le prenotazioni già fatte tengono il loro prezzo.');
    }

    public function destroy(Evento $evento, string $tariffa): RedirectResponse
    {
        Gate::authorize('update', $evento);
        $evento->tariffe()->findOrFail($tariffa)->delete();

        return redirect()->route('eventi.tariffe.index', $evento)->with('success', 'Tariffa eliminata. Le prenotazioni già fatte tengono il loro prezzo.');
    }

    /** Aggiunge alle altre date future della serie le tariffe che non hanno ancora, per nome. */
    public function copia(Evento $evento): RedirectResponse
    {
        Gate::authorize('update', $evento);
        abort_if($evento->serie_id === null, 404);
        $aggiunte = DB::transaction(function () use ($evento): int {
            $aggiunte = 0;
            $tariffe = $evento->tariffe()->attive()->get();
            foreach ($this->altreDate($evento)->get() as $data) {
                Gate::authorize('update', $data);
                $nomi = $data->tariffe()->pluck('nome')->all();
                foreach ($tariffe->whereNotIn('nome', $nomi) as $tariffa) {
                    $data->tariffe()->create($tariffa->only(['associazione_id', 'nome', 'prezzo', 'extra', 'riservata_soci', 'quantita_massima']));
                    $aggiunte++;
                }
            }

            return $aggiunte;
        });

        return redirect()->route('eventi.tariffe.index', $evento)->with('success', "Tariffe aggiunte alle altre date: {$aggiunte}.");
    }

    /** @return Builder<Evento> */
    private function altreDate(Evento $evento): Builder
    {
        return Evento::query()->where('serie_id', $evento->serie_id)->whereKeyNot($evento->id)->where('data_evento', '>', OraItaliana::adesso());
    }

    /** @return array{nome: string, prezzo: string, quantita_massima: int|null, riservata_soci: bool} */
    private function dati(Request $request): array
    {
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'prezzo' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'quantita_massima' => ['nullable', 'integer', 'between:1,100000'],
        ], [], ['quantita_massima' => 'massimo prenotabile']);

        return ['nome' => $dati['nome'], 'prezzo' => $dati['prezzo'], 'quantita_massima' => $dati['quantita_massima'] ?? null, 'riservata_soci' => $request->boolean('riservata_soci')];
    }
}
