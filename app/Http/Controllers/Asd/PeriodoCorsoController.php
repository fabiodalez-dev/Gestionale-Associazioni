<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\PeriodoCorsoRequest;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\PeriodoCorso;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Periodi datati di un centro estivo (modalità ASD/SSD, issue #83), dalla
 * scheda del corso: chi può modificare il corso li aggiunge, li cambia e li
 * elimina. Le iscrizioni già fatte tengono date e prezzo del momento.
 */
class PeriodoCorsoController extends Controller
{
    use AuthorizesRequests;

    public function store(PeriodoCorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('update', $corso);

        $corso->periodi()->create($request->dati() + ['associazione_id' => $corso->associazione_id]);

        return redirect()->route('corsi.show', $corso)->with('success', 'Periodo aggiunto.');
    }

    public function update(PeriodoCorsoRequest $request, Corso $corso, PeriodoCorso $periodo): RedirectResponse
    {
        abort_unless($periodo->corso_id === $corso->id, 404);
        $this->authorize('update', $corso);

        $periodo->update($request->dati());

        return redirect()->route('corsi.show', $corso)->with('success', 'Periodo aggiornato: prezzo e date valgono per le nuove iscrizioni.');
    }

    /**
     * Un periodo scelto da iscrizioni non ritirate non si elimina: i suoi
     * posti non si conterebbero più. Controllo ed eliminazione sotto il lock
     * del corso, come le iscrizioni e i cambi di periodo: un'iscrizione
     * concorrente non sceglie il periodo mentre si elimina.
     */
    public function destroy(Corso $corso, PeriodoCorso $periodo): RedirectResponse
    {
        abort_unless($periodo->corso_id === $corso->id, 404);
        $this->authorize('update', $corso);

        $eliminato = DB::transaction(function () use ($corso, $periodo): bool {
            Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($corso->id)->lockForUpdate()->firstOrFail();

            $usato = IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
                ->where('periodo_id', $periodo->id)
                ->whereIn('iscrizione_id', IscrizioneCorso::query()->withoutGlobalScopes()
                    ->where('stato', '!=', IscrizioneCorso::STATO_RITIRATA)
                    ->select('id'))
                ->exists();
            if ($usato) {
                return false;
            }

            $periodo->delete();

            return true;
        });

        if (! $eliminato) {
            return redirect()->route('corsi.show', $corso)
                ->with('error', 'Il periodo è scelto da iscrizioni ancora in corso: toglilo prima da quelle iscrizioni.');
        }

        return redirect()->route('corsi.show', $corso)->with('success', 'Periodo eliminato.');
    }
}
