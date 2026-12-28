<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\AccessoEsterno;
use App\Services\Accesso\AccessoEsternoNegato;
use App\Services\Accesso\SenzaPassword;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Accesso degli operatori con un servizio esterno e collegamento dal profilo
 * (#210). Valgono le stesse regole dell'accesso con password.
 */
abstract class AccessoEsternoController extends Controller
{
    public function __construct(private readonly AccessoEsterno $accesso, private readonly SenzaPassword $senzaPassword) {}

    public function accedi(Request $request): RedirectResponse
    {
        abort_unless($this->accesso->attivo(), 404);
        try {
            return redirect()->away($this->accesso->avvia($request));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    /**
     * Dal profilo, dopo la conferma della password. Una pagina e non un
     * reindirizzamento: la CSP (form-action) vale anche per i passaggi dopo
     * l'invio del modulo, e Chrome si fermerebbe sulla pagina della password.
     */
    public function collega(Request $request): Response|RedirectResponse
    {
        abort_unless($this->accesso->attivo(), 404);
        /** @var Utente $utente */
        $utente = $request->user();
        $prima = $this->senzaPassword->primaDiCollegare($request, $utente);
        if ($prima !== null) {
            return redirect()->route('profile.show')->with('error', $prima);
        }
        try {
            return $this->prosegui($this->accesso->avvia($request, $utente));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    /** Chi non ha una password conferma la propria identità rifacendo l'accesso. Poi torna dov'era. */
    public function conferma(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        abort_unless($this->senzaPassword->confermaCon($utente, $this->accesso), 404);

        // Dalla pagina «Conferma» la destinazione è già in sessione
        $prima = url()->previous();
        if ($prima !== route('password.confirm') && str_starts_with($prima, url('/').'/')) {
            redirect()->setIntendedUrl($prima);
        }
        try {
            return redirect()->away($this->accesso->avvia($request, conferma: $utente));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    /**
     * Ritorno dal servizio. Il cookie di sessione è «strict» e il browser non
     * lo manda arrivando da un altro sito: questa pagina, senza sessione,
     * prosegue dal nostro sito, dove il cookie c'è.
     */
    public function ritorno(Request $request): Response
    {
        $dati = array_filter(Arr::only($request->query(), ['code', 'state', 'error']), is_string(...));

        return $this->prosegui(route($this->accesso->sigla().'.completa', $dati));
    }

    private function prosegui(string $indirizzo): Response
    {
        return response()->view('auth.accesso-prosegui', ['prosegui' => $indirizzo, 'servizio' => $this->accesso->nome()], 200, ['Cache-Control' => 'no-store']);
    }

    public function completa(Request $request): RedirectResponse
    {
        try {
            $identita = $this->accesso->identita($request);
            $corrente = $request->user('web');

            if ($identita['collega'] !== null) {
                if (! $corrente instanceof Utente || $corrente->id !== $identita['collega']) {
                    throw new AccessoEsternoNegato('La richiesta di collegamento con '.$this->accesso->nome().' è scaduta: riprova.');
                }
                $this->accesso->collega($corrente, $identita['sub'], $identita['email']);

                return redirect()->route('profile.show')->with('success', 'Account '.$this->accesso->nome().' collegato: dal prossimo accesso puoi usare «Accedi con '.$this->accesso->nome().'».');
            }

            if ($identita['conferma'] !== null) {
                if (! $corrente instanceof Utente || $corrente->id !== $identita['conferma'] || $this->accesso->utente($identita['sub'])?->id !== $corrente->id) {
                    throw new AccessoEsternoNegato('Non è l\'account '.$this->accesso->nome().' collegato al tuo utente: riprova.');
                }
                // Google vale solo finché la verifica in due passaggi è spenta: nel frattempo può essere cambiato
                if (! $this->senzaPassword->confermaCon($corrente, $this->accesso)) {
                    throw new AccessoEsternoNegato('Con '.$this->accesso->nome().' non puoi più confermare la tua identità: usa il codice dell\'app di verifica.');
                }
                $this->senzaPassword->confermata($request, $corrente, $this->accesso->chiedeDiNuovoLAccesso());

                return redirect()->intended(route('profile.show'));
            }

            return $corrente !== null ? redirect()->route('dashboard') : $this->entra($request, $identita['sub'], $identita['email']);
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    public function scollega(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        if ($this->senzaPassword->resterebbeFuori($utente, $this->accesso)) {
            return redirect()->route('profile.show')->with('error', 'Entri solo con '.$this->accesso->nome().': senza questo collegamento resteresti fuori.');
        }
        $prima = $this->senzaPassword->primaDiCollegare($request, $utente);
        if ($prima !== null) {
            return redirect()->route('profile.show')->with('error', $prima);
        }
        $this->accesso->scollega($utente);

        return redirect()->route('profile.show')->with('success', 'Account '.$this->accesso->nome().' scollegato'.($this->senzaPassword->riguarda($utente) ? '.' : ': entri con email e password.'));
    }

    private function rifiutato(Request $request, AccessoEsternoNegato $e): RedirectResponse
    {
        return $request->user('web') !== null
            ? redirect()->route('profile.show')->with('error', $e->getMessage())
            : redirect()->route('login')->withErrors([$this->accesso->sigla() => $e->getMessage()]);
    }

    private function entra(Request $request, string $sub, string $email): RedirectResponse
    {
        $utente = $this->accesso->utente($sub);
        $motivo = $utente === null
            ? 'Questo account '.$this->accesso->nome().' non è collegato a nessun utente: entra con la password e collegalo dal tuo profilo.'
            : $utente->accessoNegato();
        if ($utente === null || $motivo !== null) {
            event(new Failed('web', $utente, ['email' => $utente->email ?? $email]));

            throw new AccessoEsternoNegato((string) $motivo);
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
