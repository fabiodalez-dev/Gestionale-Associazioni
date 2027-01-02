<?php

namespace App\Http\Requests\Auth;

use App\Models\Utente;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * La pagina del codice, aperta o inviata. Chi era già lì quando il suo doppio
 * fattore è stato tolto (#515) torna al login: un codice da scrivere non c'è
 * più, e Fortify proverebbe a decifrare un segreto vuoto.
 */
class VerificaDueFattoriRequest extends TwoFactorLoginRequest
{
    protected function prepareForValidation(): void
    {
        $utente = $this->hasChallengedUser() ? $this->challengedUser() : null;
        if ($utente instanceof Utente && ! $utente->hasEnabledTwoFactorAuthentication()) {
            $this->session()->forget(['login.id', 'login.remember']);

            throw new HttpResponseException(redirect()->route('login')->with('status', 'La verifica in due passaggi non è più attiva: accedi di nuovo.'));
        }
    }
}
