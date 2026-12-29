<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Utente;
use App\Services\Accesso\LogSicurezza;
use App\Services\Accesso\SenzaPassword;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Per le azioni più delicate: password e codice di verifica chiesti di nuovo.
 * Chi entra solo con l'SSO rifà l'accesso al posto della password; con Google,
 * che non lo permette, resta il solo codice.
 */
trait ConfermaIdentita
{
    /** Password e codice dell'app di verifica, appena scritti. */
    private function confermaIdentita(Request $request, Utente $utente): void
    {
        $this->confermaCodice($request, $utente, true);
    }

    /** Il solo codice, con la password se $anchePassword e la persona ne ha una. */
    private function confermaCodice(Request $request, Utente $utente, bool $anchePassword = false): void
    {
        if ($utente->two_factor_secret === null || $utente->two_factor_confirmed_at === null) {
            throw ValidationException::withMessages(['codice' => 'Attiva prima la verifica in due passaggi dal tuo profilo.']);
        }
        $senzaPassword = app(SenzaPassword::class);
        $conPassword = $anchePassword && ! $senzaPassword->riguarda($utente);
        $servizio = $anchePassword ? $senzaPassword->daRiconfermare($request, $utente) : null;
        if ($servizio !== null) {
            throw ValidationException::withMessages(['codice' => 'Prima conferma la tua identità con '.$servizio->nome().', poi scrivi il codice.']);
        }
        $dati = $request->validate(($conPassword ? ['password' => ['required', 'string']] : []) + ['codice' => ['required', 'string', 'max:10']]);
        $chiave = 'conferma-identita:'.$utente->id;
        if (RateLimiter::tooManyAttempts($chiave, 5)) {
            throw ValidationException::withMessages(['codice' => 'Troppi tentativi: riprova tra qualche minuto.']);
        }
        RateLimiter::hit($chiave, 600);
        try {
            $segreto = decrypt($utente->two_factor_secret);
        } catch (DecryptException) {
            $segreto = null;
        }
        $giusti = (! $conPassword || Hash::check($dati['password'], (string) $utente->password_hash))
            && is_string($segreto)
            && app(TwoFactorAuthenticationProvider::class)->verify($segreto, preg_replace('/\s+/', '', $dati['codice']) ?? '');
        if (! $giusti) {
            LogSicurezza::scrivi('conferma_identita_fallita', 'web');
            throw ValidationException::withMessages(['codice' => ($conPassword ? 'Password o codice non corretti.' : 'Codice non corretto.').' Ogni codice vale una volta sola: se l\'hai appena usato aspetta il prossimo.']);
        }
        RateLimiter::clear($chiave);
    }
}
