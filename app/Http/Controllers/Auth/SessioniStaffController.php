<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SessioneStaff;
use App\Models\Utente;
use App\Services\Accesso\SessioniStaff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** «Dove sei connesso» nel profilo: ognuno chiude i propri accessi, mai quelli di altri. */
class SessioniStaffController extends Controller
{
    public function __construct(private readonly SessioniStaff $sessioni) {}

    public function chiudi(Request $request, string $sessione): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $riga = SessioneStaff::query()->di($utente)->findOrFail($sessione);
        abort_if($riga->id === $this->sessioni->corrente($request, $utente), 404);

        // Già chiusa da un'altra scheda: stesso esito
        $this->sessioni->chiudiAltri($request, $utente, $riga);

        return $this->torna('Accesso chiuso: '.$riga->descrizione.'.');
    }

    public function chiudiTutte(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $quanti = $this->sessioni->chiudiAltri($request, $utente);

        return $this->torna($quanti === 0 ? 'Non eri connesso da altri dispositivi.' : 'Chiusi tutti gli altri accessi: resti connesso solo qui.');
    }

    private function torna(string $messaggio): RedirectResponse
    {
        return redirect()->to(route('profile.show').'#dispositivi')->with('success', $messaggio);
    }
}
