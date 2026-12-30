<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Accesso\AccessoConLink;
use App\Services\Accesso\PasskeySoci;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Accesso con un link via email, per l'area soci (/area-soci) e per gli
 * account del sito (/a/{associazione}). L'apertura del link mostra un
 * pulsante: l'anteprima dei programmi di posta non lo consuma.
 */
class AccessoConLinkController extends Controller
{
    public function __construct(private readonly AccessoConLink $accesso) {}

    public function richiedi(Request $request): RedirectResponse
    {
        $associazione = $this->associazione($request);
        abort_unless($associazione === null ? AccessoConLink::attivoDaQualcheParte() : AccessoConLink::attivo($associazione), 404);
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];

        // Dopo la risposta: né il testo né il tempo dicono se l'email esiste
        defer(fn () => $associazione === null
            ? $this->accesso->mandaASoci($email)
            : $this->accesso->mandaAdAccount($associazione, $email));

        return back()->with('status', __('Se l\'indirizzo email è registrato, tra poco ricevi un link per entrare. Vale :minuti minuti.', ['minuti' => AccessoConLink::MINUTI]));
    }

    public function mostra(Request $request): Response
    {
        $associazione = $this->associazione($request);
        $link = $this->accesso->trova($this->guard($associazione), (string) $request->route('token'), $associazione?->id);

        return response()->view('accesso-link', [
            'persona' => $link === null ? null : $this->accesso->persona($link),
            'nomeAssociazione' => $link?->associazione?->nome,
            'login' => $this->login($associazione),
        ], $link === null ? 410 : 200, ['Cache-Control' => 'no-store']);
    }

    public function entra(Request $request, PasskeySoci $passkey): RedirectResponse
    {
        $associazione = $this->associazione($request);
        $persona = $this->accesso->entra($this->guard($associazione), (string) $request->route('token'), $associazione?->id);
        if ($persona === null) {
            return redirect()->to($this->login($associazione))->withErrors(['email' => __('Il link non è più valido: chiedine un altro.')]);
        }

        // Anti session-fixation, come nell'accesso con password
        $request->session()->regenerate();
        if ($persona instanceof Socio) {
            $passkey->conferma($request, $persona);
        }
        if ($persona instanceof Account) {
            $persona->forceFill(['ultimo_accesso_at' => now()])->save();
        }

        return redirect()->intended($associazione === null ? route('area-soci.dashboard') : route('pubblico.home.show', $associazione->slug));
    }

    /** Null nell'area soci, che ha un accesso unico per tutte le associazioni. */
    private function associazione(Request $request): ?Associazione
    {
        // Sulle pagine del sito l'ha già risolta il middleware tenant.pubblico
        return $request->route('associazione') === null
            ? null
            : Associazione::query()->findOrFail(app('tenant.pubblico'));
    }

    private function guard(?Associazione $associazione): string
    {
        return $associazione === null ? 'socio' : 'account';
    }

    private function login(?Associazione $associazione): string
    {
        return $associazione === null ? route('area-soci.login') : route('pubblico.login', $associazione->slug);
    }
}
