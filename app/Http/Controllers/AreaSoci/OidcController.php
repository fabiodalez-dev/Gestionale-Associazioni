<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Http\Requests\AreaSoci\LoginSocioRequest;
use App\Models\Socio;
use App\Services\Accesso\AccessoEsterno;
use App\Services\Accesso\AccessoEsternoNegato;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\OidcSoci;
use App\Services\Accesso\PasskeySoci;
use App\Services\Accesso\SessioniOidcSoci;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Accesso all'area soci con il provider OpenID Connect (#500). Al ritorno passa
 * dallo stesso indirizzo dello staff, che porta qui le richieste nate qui.
 */
class OidcController extends Controller
{
    public function __construct(private readonly OidcSoci $accesso) {}

    public function entra(Request $request): RedirectResponse
    {
        abort_unless($this->accesso->daQualcheParte(), 404);
        if (Auth::guard('socio')->check()) {
            return redirect()->route('area-soci.dashboard');
        }
        try {
            return redirect()->away($this->accesso->avvia($request));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($e);
        }
    }

    /**
     * Una pagina e non un reindirizzamento: la CSP (form-action) vale anche per
     * i passaggi dopo l'invio del modulo.
     */
    public function collega(Request $request, PasskeySoci $conferma): Response|RedirectResponse
    {
        $socio = $this->socio($request);
        abort_unless($this->accesso->attivo($socio->associazione), 404);
        $this->pretendiConferma($request, $socio, $conferma);
        try {
            return response()->view('auth.accesso-prosegui', ['prosegui' => $this->accesso->avvia($request, $socio), 'servizio' => $this->accesso->nome()], 200, ['Cache-Control' => 'no-store']);
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($e);
        }
    }

    /** Si può togliere anche quando l'associazione o il provider non ci sono più. */
    public function scollega(Request $request, PasskeySoci $conferma): RedirectResponse
    {
        $socio = $this->socio($request);
        $this->pretendiConferma($request, $socio, $conferma);
        $this->accesso->scollega($socio);
        SessioniOidcSoci::dimentica($request); // Ha appena confermato chi è: resta dentro

        return $this->alProfilo()->with('success', 'Account '.$this->accesso->nome().' scollegato: entri con email e password.');
    }

    /** Un operatore può solo togliere il collegamento, mai crearlo: con l'area soci si vota. */
    public function scollegaDaOperatore(Request $request, Socio $socio): RedirectResponse
    {
        Gate::authorize('update', $socio);
        $this->accesso->scollega($socio, $request->user('web'));

        return redirect()->route('soci.show', $socio)->with('success', 'Account '.$this->accesso->nome().' scollegato da '.$socio->nome_completo.'.');
    }

    /** Ritorno dal provider: lo chiama AccessoOidcController quando la richiesta è nata nell'area soci. */
    public function completa(Request $request, AccessoOidc $oidc): RedirectResponse
    {
        try {
            $identita = $oidc->identita($request);
            if ($identita['azione'] === AccessoEsterno::SOCIO_COLLEGA) {
                $socio = $request->user('socio');
                $this->accesso->collega($socio instanceof Socio ? $socio : null, $identita);

                return $this->alProfilo()->with('success', 'Account '.$this->accesso->nome().' collegato: dal prossimo accesso puoi usare «Accedi con '.$this->accesso->nome().'».');
            }
            if (Auth::guard('socio')->check()) {
                return redirect()->route('area-soci.dashboard');
            }
            $schede = $this->accesso->schede($identita);
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($e);
        }

        $accesso = SessioniOidcSoci::accesso($identita);
        if ($schede->count() > 1) {
            $request->session()->put(LoginSocioRequest::SESSIONE_SCELTA, LoginSocioRequest::scelta($schede) + ['servizio' => $this->accesso->nome(), 'oidc' => $accesso]);
            $request->session()->regenerate();

            return redirect()->route('area-soci.login');
        }
        // Non vale come conferma dell'identità: la sessione sul provider poteva essere già aperta
        Auth::guard('socio')->login($schede->firstOrFail());
        SessioniOidcSoci::segna($request, $accesso);
        $request->session()->forget(LoginSocioRequest::SESSIONE_SCELTA);
        $request->session()->regenerate();

        return redirect()->intended(route('area-soci.dashboard'));
    }

    private function pretendiConferma(Request $request, Socio $socio, PasskeySoci $conferma): void
    {
        $password = $request->input('password');
        if (! $conferma->confermato($request, $socio, is_string($password) ? $password : null)) {
            throw ValidationException::withMessages(['oidc' => 'Scrivi la tua password attuale per confermare che sei tu.']);
        }
    }

    private function rifiutato(AccessoEsternoNegato $e): RedirectResponse
    {
        return (Auth::guard('socio')->check() ? $this->alProfilo() : redirect()->route('area-soci.login'))->withErrors(['oidc' => $e->getMessage()]);
    }

    private function alProfilo(): RedirectResponse
    {
        return redirect()->to(route('area-soci.profilo').'#oidc');
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio */
        return $request->user('socio');
    }
}
