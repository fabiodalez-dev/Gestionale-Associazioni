<?php

namespace App\Http\Middleware;

use App\Models\Utente;
use App\Services\Accesso\PonteAreaSoci;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SessioniOidcSoci;
use App\Services\Accesso\SessioniStaff;
use App\Services\Accesso\SoloSso;
use App\Support\LegameSessione;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo stato `attivo` dell'utente staff vale a ogni richiesta, non solo al
 * login con password: un utente disattivato dal super admin perde subito
 * la sessione aperta e il remember-me, invece di restare dentro fino alla
 * scadenza (come accade per soci e account con EnsureSocioValido /
 * EnsureAccountValido). Così anche la data di fine dell'accesso.
 *
 * Lo stesso vale per la password: quando cambia, le sessioni aperte altrove
 * si chiudono alla richiesta successiva, con qualsiasi driver di sessione.
 * E per le sessioni che la persona ha chiuso dal profilo («Dove sei connesso»),
 * che il provider OpenID Connect ha detto di chiudere
 * o che ha aperto con la password, se ora si entra solo con l'SSO.
 * L'area soci aperta dal pannello si chiude con lui, o se il collegamento non c'è più.
 */
class EnsureUtenteAttivo
{
    public function __construct(private readonly SessioniStaff $sessioni, private readonly SoloSso $soloSso, private readonly PonteAreaSoci $ponte) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->ponte->controlla($request);
        SessioniOidcSoci::controlla($request);
        $utente = $request->user('web');

        if ($utente instanceof Utente && ! $utente->attivo) {
            Auth::guard('web')->logout();

            return $this->tornaAlLogin($request, 'Il tuo account è stato disattivato. Contatta l\'amministratore.');
        }

        if ($utente instanceof Utente && $utente->accessoScaduto()) {
            Auth::guard('web')->logout();

            return $this->tornaAlLogin($request, (string) $utente->accessoNegato());
        }

        if ($utente instanceof Utente && ! LegameSessione::valida($request, 'web')) {
            LegameSessione::chiudiSoloQuesta($request, 'web');

            return $this->tornaAlLogin($request, 'La password è stata cambiata: accedi di nuovo.');
        }

        if ($utente instanceof Utente && ! $this->sessioni->valida($request, $utente)) {
            LegameSessione::chiudiSoloQuesta($request, 'web');

            return $this->tornaAlLogin($request, 'Questo accesso è stato chiuso da un altro dispositivo o dal servizio con cui eri entrato: accedi di nuovo.');
        }

        if ($utente instanceof Utente && ! $this->soloSso->sessioneValida($request, $utente)) {
            LegameSessione::chiudiSoloQuesta($request, 'web');

            return $this->tornaAlLogin($request, $this->soloSso->messaggio());
        }

        return $next($request);
    }

    private function tornaAlLogin(Request $request, string $messaggio): Response
    {
        $this->ponte->chiudi($request);
        // Il tenant selezionato e la conferma della password non sopravvivono al logout forzato
        $request->session()->forget(['associazione_id', 'associazione_nome', 'auth.password_confirmed_at', SenzaPassword::SESSIONE, SoloSso::SESSIONE, SessioniStaff::SESSIONE]);
        // regenerate (non invalidate): le altre guard nello stesso browser sopravvivono
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['email' => $messaggio]);
    }
}
