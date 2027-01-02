<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Requests\Auth\VerificaDueFattoriRequest;
use App\Models\PasskeySocio;
use App\Models\Utente;
use App\Services\Accesso\LogSicurezza;
use App\Services\Accesso\SessioniStaff;
use App\Services\Accesso\SoloSso;
use App\Support\LimiteAccessi;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Laravel\Fortify\Http\Responses\FailedPasswordConfirmationResponse as RispostaConfermaFallita;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TwoFactorLoginRequest::class, VerificaDueFattoriRequest::class);

        // Dopo il login (anche con 2FA) si atterra sulla dashboard
        $this->app->singleton(LoginResponse::class, fn () => new class implements LoginResponse
        {
            public function toResponse($request)
            {
                return redirect()->intended(route('dashboard'));
            }
        });

        $this->app->singleton(TwoFactorLoginResponse::class, fn () => new class implements TwoFactorLoginResponse
        {
            public function toResponse($request)
            {
                return redirect()->intended(route('dashboard'));
            }
        });

        // Recupero password: un'email inesistente riceve la stessa risposta di una valida,
        // per non rivelare quali indirizzi hanno un account. Il throttle resta un errore.
        // Password sbagliata nella pagina di conferma: la risposta di Fortify, più la riga nel log di sicurezza
        $this->app->singleton(FailedPasswordConfirmationResponse::class, fn () => new class extends RispostaConfermaFallita
        {
            public function toResponse($request)
            {
                LogSicurezza::scrivi('conferma_identita_fallita', 'web');

                return parent::toResponse($request);
            }
        });
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, fn ($app, array $params = []) => new class($params['status'] ?? '') implements FailedPasswordResetLinkRequestResponse
        {
            public function __construct(private string $status) {}

            public function toResponse($request)
            {
                if ($this->status === Password::INVALID_USER) {
                    return back()->with('status', trans(Password::RESET_LINK_SENT));
                }

                return back()->withInput($request->only('email'))->withErrors(['email' => trans($this->status)]);
            }
        });

        // Dopo il logout si torna alla pagina di login, che non deve far rientrare da sola
        $this->app->singleton(LogoutResponse::class, fn () => new class implements LogoutResponse
        {
            public function toResponse($request)
            {
                return redirect()->route('login', SoloSso::vaDiretto() ? ['uscita' => 1] : []);
            }
        });
    }

    public function boot(): void
    {
        // Le passkey sono solo dei soci: lo staff ha password, SSO e verifica in due passaggi
        Passkeys::usePasskeyModel(PasskeySocio::class);
        Fortify::loginView(function (Request $request) {
            $servizio = app(SoloSso::class)->diretto($request);

            // Una pagina e non un reindirizzamento: partendo da qui il browser manda il cookie di sessione
            return $servizio === null ? view('auth.login') : view('auth.accesso-prosegui', ['prosegui' => route($servizio->sigla().'.accedi'), 'servizio' => $servizio->nome()]);
        });
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));

        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        /*
         * Autenticazione personalizzata sulla tabella `utenti`:
         * - messaggio unico "Credenziali non valide." per email inesistente o password errata
         *   (nessuna user enumeration, come nel legacy);
         * - account disattivato: messaggio dedicato (comportamento legacy preservato).
         */
        Fortify::authenticateUsing(function (Request $request): ?Utente {
            if (SoloSso::attivo()) {
                throw ValidationException::withMessages([Fortify::username() => app(SoloSso::class)->messaggio()]);
            }

            $utente = Utente::query()
                ->where('email', Str::lower((string) $request->input('email')))
                ->first();

            if (! $utente || ! Hash::check((string) $request->input('password'), (string) $utente->password_hash)) {
                return null;
            }

            $motivo = $utente->accessoNegato();
            if ($motivo !== null) {
                throw ValidationException::withMessages([Fortify::username() => $motivo]);
            }
            app(SessioniStaff::class)->senzaProvider($request);

            return $utente;
        });

        // Rate limiting login: tentativi al minuto per combinazione email+IP (AUTH_LOGIN_ATTEMPTS, default 5)
        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower((string) $request->input(Fortify::username()));

            // Durata del blocco e azzeramento dal super admin: App\Support\LimiteAccessi
            return Limit::perMinutes(LimiteAccessi::minutiBlocco(), max(1, (int) config('auth.login_max_attempts', 5)))
                // Come il database: le varianti accentate dello stesso indirizzo contano insieme
                ->by(LimiteAccessi::chiave(Str::transliterate($email.'|'.$request->ip())));
        });

        // Rate limiting sulla challenge 2FA: 5 tentativi al minuto per sessione di login
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Accesso con Google e con l'SSO: ogni ingresso conta due richieste (andata e ritorno)
        foreach (['google', 'oidc'] as $servizio) {
            RateLimiter::for($servizio, fn (Request $request) => Limit::perMinute(20)->by(LimiteAccessi::chiave($servizio.'|'.$request->ip())));
        }

        // Gli avvisi di uscita arrivano tutti dal server del provider: un logout di massa ne manda molti insieme
        RateLimiter::for('oidc-uscita', fn (Request $request) => Limit::perMinute(300)->by(LimiteAccessi::chiave('oidc-uscita|'.$request->ip())));

        $this->limitaRecuperoPassword();
    }

    /**
     * Throttle per IP sulle rotte di recupero password registrate da Fortify
     * (che non prevede un limiter dedicato): 5 richieste di link e 10 tentativi
     * di reset al minuto, come sul frontend pubblico. Fortify registra le rotte
     * nel boot del proprio provider, che gira DOPO questo: il middleware viene
     * aggiunto a boot completato. Con la cache delle rotte il middleware finisce
     * nella cache stessa (route:cache avvia l'app per intero prima di compilarla).
     */
    private function limitaRecuperoPassword(): void
    {
        $this->app->booted(function (): void {
            // Con le rotte in cache il middleware è già nella cache stessa:
            // la scansione istanzierebbe ogni rotta a ogni richiesta
            if ($this->app->routesAreCached()) {
                return;
            }

            $limiti = [
                'password.email' => 'throttle:5,1',
                'password.update' => 'throttle:10,1',
            ];

            // Scansione diretta: la mappa dei nomi (getByName) viene ricostruita
            // dal RouteServiceProvider in un altro callback booted
            foreach (Route::getRoutes()->getRoutes() as $rotta) {
                $middleware = $limiti[(string) $rotta->getName()] ?? null;

                if ($middleware !== null && ! in_array($middleware, $rotta->middleware(), true)) {
                    $rotta->middleware($middleware);
                }
            }
        });
    }
}
