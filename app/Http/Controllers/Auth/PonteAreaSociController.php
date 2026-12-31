<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\PonteAreaSoci;
use App\Services\Accesso\SenzaPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** «La mia area soci» dal pannello (#411). */
class PonteAreaSociController extends Controller
{
    public function __construct(private readonly PonteAreaSoci $ponte) {}

    public function entra(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $socio = $this->ponte->socio($utente);
        if ($socio === null) {
            return redirect()->route('profile.show')->with('error', 'La tua scheda socio non è collegata, o il collegamento non vale più: entra nell\'area soci e collegala di nuovo da qui.');
        }
        $this->ponte->entra($request, $utente, $socio);

        return redirect()->route('area-soci.dashboard');
    }

    public function collega(Request $request, SenzaPassword $senzaPassword): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $prima = $senzaPassword->primaDiCollegare($request, $utente);
        if ($prima !== null) {
            return redirect()->route('profile.show')->with('error', $prima);
        }
        $socio = $this->ponte->daCollegare($request, $utente);
        if ($socio === null) {
            return redirect()->route('profile.show')->with('error', 'Prima entra nell\'area soci della tua associazione in questo stesso browser, poi torna qui.');
        }

        return $this->ponte->collega($utente, $socio)
            ? redirect()->route('profile.show')->with('success', 'Scheda socio collegata: trovi «La mia area soci» nel menu con il tuo nome.')
            : redirect()->route('profile.show')->with('error', 'Questa scheda socio è già collegata a un altro operatore.');
    }

    public function scollega(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $this->ponte->scollega($utente, $utente);

        return redirect()->route('profile.show')->with('success', 'Scheda socio scollegata.');
    }

    /** Un amministratore può solo togliere il collegamento, mai crearlo. */
    public function scollegaAltri(Request $request, Utente $utente): RedirectResponse
    {
        Gate::authorize('update', $utente);
        /** @var Utente $chi */
        $chi = $request->user();
        $this->ponte->scollega($utente, $chi);

        return redirect()->route('amministratori.index')->with('success', 'Scheda socio scollegata da '.$utente->nome_completo.'.');
    }
}
