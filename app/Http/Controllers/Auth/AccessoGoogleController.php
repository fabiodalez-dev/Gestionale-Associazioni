<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\AccessoGoogleNegato;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Accesso degli operatori con Google e collegamento dal profilo (#210).
 * Valgono le stesse regole dell'accesso con password.
 */
class AccessoGoogleController extends Controller
{
    public function __construct(private readonly AccessoGoogle $google) {}

    public function accedi(Request $request): RedirectResponse
    {
        abort_unless($this->google->attivo(), 404);

        return redirect()->away($this->google->avvia($request));
    }

    /**
     * Dal profilo, dopo la conferma della password. Una pagina e non un
     * reindirizzamento: la CSP (form-action) vale anche per i passaggi dopo
     * l'invio del modulo, e Chrome si fermerebbe sulla pagina della password.
     */
    public function collega(Request $request): Response
    {
        abort_unless($this->google->attivo(), 404);
        /** @var Utente $utente */
        $utente = $request->user();

        return $this->prosegui($this->google->avvia($request, $utente));
    }

    /**
     * Ritorno da Google. Il cookie di sessione è «strict» e il browser non lo
     * manda arrivando da un altro sito: questa pagina, senza sessione,
     * prosegue dal nostro sito, dove il cookie c'è.
     */
    public function ritorno(Request $request): Response
    {
        $dati = array_filter(Arr::only($request->query(), ['code', 'state', 'error']), is_string(...));

        return $this->prosegui(route('google.completa', $dati));
    }

    private function prosegui(string $indirizzo): Response
    {
        return response()->view('auth.google-prosegui', ['prosegui' => $indirizzo], 200, ['Cache-Control' => 'no-store']);
    }

    public function completa(Request $request): RedirectResponse
    {
        try {
            $identita = $this->google->identita($request);
            $corrente = $request->user('web');

            if ($identita['collega'] !== null) {
                if (! $corrente instanceof Utente || $corrente->id !== $identita['collega']) {
                    throw new AccessoGoogleNegato('La richiesta di collegamento con Google è scaduta: riprova.');
                }
                $this->google->collega($corrente, $identita['sub'], $identita['email']);

                return redirect()->route('profile.show')->with('success', 'Account Google collegato: dal prossimo accesso puoi usare «Accedi con Google».');
            }

            return $corrente !== null ? redirect()->route('dashboard') : $this->entra($request, $identita['sub'], $identita['email']);
        } catch (AccessoGoogleNegato $e) {
            return $request->user('web') !== null
                ? redirect()->route('profile.show')->with('error', $e->getMessage())
                : redirect()->route('login')->withErrors(['google' => $e->getMessage()]);
        }
    }

    public function scollega(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $this->google->scollega($utente);

        return redirect()->route('profile.show')->with('success', 'Account Google scollegato: entri con email e password.');
    }

    private function entra(Request $request, string $sub, string $email): RedirectResponse
    {
        $utente = $this->google->utente($sub);
        $motivo = $utente === null
            ? 'Questo account Google non è collegato a nessun utente: entra con la password e collegalo dal tuo profilo.'
            : $utente->accessoNegato();
        if ($utente === null || $motivo !== null) {
            event(new Failed('web', $utente, ['email' => $utente->email ?? $email]));

            throw new AccessoGoogleNegato((string) $motivo);
        }

        // Come Fortify dopo la password: la sessione si apre solo con il codice
        if ($utente->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $utente->getKey(), 'login.remember' => false]);

            return redirect()->route('two-factor.login');
        }

        Auth::guard('web')->login($utente);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }
}
