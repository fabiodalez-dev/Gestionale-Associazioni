<?php

namespace App\Http\Controllers\Corsi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Corsi\PianoCorsoRequest;
use App\Models\Corso;
use App\Models\PianoCorso;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Piani tariffari di un corso (#111): aggiunta, modifica ed eliminazione.
 * Una modifica vale per le iscrizioni successive; un piano usato da
 * iscrizioni non si elimina, si disattiva.
 */
class PianoCorsoController extends Controller
{
    use AuthorizesRequests;

    public function store(PianoCorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('gestisciPiani', $corso);

        $corso->piani()->create([...$request->datiPiano(), 'associazione_id' => $corso->associazione_id]);

        return redirect()
            ->to(route('corsi.show', $corso).'#piani')
            ->with('success', 'Piano tariffario aggiunto.');
    }

    public function update(PianoCorsoRequest $request, Corso $corso, PianoCorso $piano): RedirectResponse
    {
        $this->authorize('gestisciPiani', $corso);
        abort_unless($piano->corso_id === $corso->id, 404);

        $piano->update($request->datiPiano());

        return redirect()
            ->to(route('corsi.show', $corso).'#piani')
            ->with('success', 'Piano tariffario aggiornato: vale per le prossime iscrizioni, le quote già generate non cambiano.');
    }

    public function destroy(Corso $corso, PianoCorso $piano): RedirectResponse
    {
        $this->authorize('delete', $corso);
        abort_unless($piano->corso_id === $corso->id, 404);

        // Controllo ed eliminazione con il corso bloccato, come l'iscrizione:
        // un'iscrizione concorrente non resta senza piano
        $eliminato = DB::transaction(function () use ($corso, $piano): bool {
            Corso::query()->whereKey($corso->getKey())->lockForUpdate()->first();

            if ($piano->iscrizioni()->withoutGlobalScope('sede')->exists()) {
                return false;
            }

            return (bool) $piano->delete();
        });

        if (! $eliminato) {
            return redirect()
                ->to(route('corsi.show', $corso).'#piani')
                ->with('error', 'Il piano è usato da iscrizioni: disattivalo invece di eliminarlo.');
        }

        return redirect()
            ->to(route('corsi.show', $corso).'#piani')
            ->with('success', 'Piano tariffario eliminato.');
    }
}
