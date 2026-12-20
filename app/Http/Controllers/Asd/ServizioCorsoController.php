<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\ServizioCorsoRequest;
use App\Models\Corso;
use App\Models\ServizioCorso;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

/**
 * Servizi opzionali di un corso o centro estivo (modalità ASD/SSD, issue
 * #83, fase 7), dalla scheda del corso: chi può modificare il corso li
 * aggiunge, li cambia, li toglie dal listino o li elimina. Le iscrizioni
 * già fatte tengono nome e prezzo del momento.
 */
class ServizioCorsoController extends Controller
{
    use AuthorizesRequests;

    public function store(ServizioCorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('update', $corso);

        $corso->servizi()->create($request->dati() + ['associazione_id' => $corso->associazione_id]);

        return redirect()->route('corsi.show', $corso)->with('success', 'Servizio aggiunto.');
    }

    public function update(ServizioCorsoRequest $request, Corso $corso, ServizioCorso $servizio): RedirectResponse
    {
        abort_unless($servizio->corso_id === $corso->id, 404);
        $this->authorize('update', $corso);

        $servizio->update($request->dati());

        return redirect()->route('corsi.show', $corso)->with('success', 'Servizio aggiornato: vale per le nuove iscrizioni.');
    }

    public function destroy(Corso $corso, ServizioCorso $servizio): RedirectResponse
    {
        abort_unless($servizio->corso_id === $corso->id, 404);
        $this->authorize('update', $corso);

        $servizio->delete();

        return redirect()->route('corsi.show', $corso)->with('success', 'Servizio eliminato: le iscrizioni già fatte lo mantengono.');
    }
}
