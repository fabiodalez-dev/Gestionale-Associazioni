<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Utente;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/** Per le azioni più delicate: password e codice di verifica chiesti di nuovo. */
trait ConfermaIdentita
{
    /** Password e codice dell'app di verifica, appena scritti. */
    private function confermaIdentita(Request $request, Utente $utente): void
    {
        if ($utente->two_factor_secret === null || $utente->two_factor_confirmed_at === null) {
            throw ValidationException::withMessages(['codice' => 'Attiva prima la verifica in due passaggi dal tuo profilo.']);
        }
        $dati = $request->validate(['password' => ['required', 'string'], 'codice' => ['required', 'string', 'max:10']]);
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
        $giusti = Hash::check($dati['password'], (string) $utente->password_hash)
            && is_string($segreto)
            && app(TwoFactorAuthenticationProvider::class)->verify($segreto, preg_replace('/\s+/', '', $dati['codice']) ?? '');
        if (! $giusti) {
            throw ValidationException::withMessages(['codice' => 'Password o codice non corretti. Ogni codice vale una volta sola: se l\'hai appena usato aspetta il prossimo.']);
        }
        RateLimiter::clear($chiave);
    }
}
