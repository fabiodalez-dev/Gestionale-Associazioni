<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\AccessoEsterno;
use App\Services\Accesso\AccessoEsternoNegato;
use App\Services\Accesso\AccessoEsternoNonAmmesso;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SessioniStaff;
use App\Services\Accesso\SoloSso;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Accesso degli operatori con un servizio esterno e collegamento dal profilo
 * (#210). Valgono le stesse regole dell'accesso con password.
 */
abstract class AccessoEsternoController extends Controller
{
    private const INVITO_SCADUTO = 'Questo invito non è più valido: chiedi un nuovo invito all\'amministratore.';

    public function __construct(private readonly AccessoEsterno $accesso, private readonly SenzaPassword $senzaPassword, private readonly SoloSso $soloSso, private readonly SessioniStaff $sessioni) {}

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
            return $this->prosegui($this->accesso->avvia($request, 'collega', $utente));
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
            return redirect()->away($this->accesso->avvia($request, 'conferma', $utente));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    /** Dal link di invito: chi è invitato collega il suo account ed entra, senza scegliere una password. */
    public function invito(Request $request, Utente $utente): RedirectResponse
    {
        $nonce = $request->query('nonce');
        $nonce = is_string($nonce) ? $nonce : null;
        abort_unless($this->accesso->attivo(), 404);
        abort_unless($utente->invitoValido($nonce), 403, self::INVITO_SCADUTO);
        try {
            return redirect()->away($this->accesso->avvia($request, 'invito', $utente, $nonce));
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e, true);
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
        $azione = $this->accesso->azioneInCorso($request);
        $daInvito = $azione === 'invito';
        try {
            $identita = $this->accesso->identita($request);
        } catch (AccessoEsternoNegato $e) {
            if ($e instanceof AccessoEsternoNonAmmesso && ($azione === null || $daInvito) && $request->user('web') === null) {
                $utente = $this->accesso->utente($e->sub);
                event(new Failed('web', $utente, ['email' => $utente->email ?? $e->email]));
            }

            return $this->rifiutato($request, $e, $daInvito);
        }

        try {
            return match ($identita['azione']) {
                'collega' => $this->completaCollegamento($request, $identita),
                'conferma' => $this->completaConferma($request, $identita),
                'invito' => $this->completaInvito($request, $identita),
                default => $request->user('web') !== null ? redirect()->route('dashboard') : $this->entra($request, $identita),
            };
        } catch (AccessoEsternoNegato $e) {
            return $this->rifiutato($request, $e);
        }
    }

    /** @param  array{sub: string, email: string, utente: ?string, sessione: array{issuer: string, sid: ?string}|null}  $identita */
    private function completaCollegamento(Request $request, array $identita): RedirectResponse
    {
        $utente = $request->user('web');
        if (! $utente instanceof Utente || $utente->id !== $identita['utente']) {
            throw new AccessoEsternoNegato('La richiesta di collegamento con '.$this->accesso->nome().' è scaduta: riprova.');
        }
        $this->accesso->collega($utente, $identita['sub'], $identita['email']);
        $this->soloSso->segna($request, $utente, $this->accesso);
        $this->sessioni->daProvider($request, $utente, $identita['sessione']);

        return redirect()->route('profile.show')->with('success', 'Account '.$this->accesso->nome().' collegato: dal prossimo accesso puoi usare «Accedi con '.$this->accesso->nome().'».');
    }

    /** @param  array{sub: string, utente: ?string, sessione: array{issuer: string, sid: ?string}|null}  $identita */
    private function completaConferma(Request $request, array $identita): RedirectResponse
    {
        $utente = $request->user('web');
        if (! $utente instanceof Utente || $utente->id !== $identita['utente'] || $this->accesso->utente($identita['sub'])?->id !== $utente->id) {
            throw new AccessoEsternoNegato('Non è l\'account '.$this->accesso->nome().' collegato al tuo utente: riprova.');
        }
        // Google vale solo finché la verifica in due passaggi è spenta: nel frattempo può essere cambiato
        if (! $this->senzaPassword->confermaCon($utente, $this->accesso)) {
            throw new AccessoEsternoNegato('Con '.$this->accesso->nome().' non puoi più confermare la tua identità: usa il codice dell\'app di verifica.');
        }
        $this->senzaPassword->confermata($request, $utente, $this->accesso->chiedeDiNuovoLAccesso());
        if ($this->accesso->chiedeDiNuovoLAccesso()) {
            // Un accesso rifatto vale quanto un'entrata dal login
            $this->soloSso->segna($request, $utente, $this->accesso);
            $this->sessioni->daProvider($request, $utente, $identita['sessione']);
        }

        return redirect()->intended(route('profile.show'));
    }

    /** @param  array{sub: string, email: string, utente: ?string, invito: ?string, sessione: array{issuer: string, sid: ?string}|null}  $identita */
    private function completaInvito(Request $request, array $identita): RedirectResponse
    {
        if ($request->user('web') !== null) {
            throw new AccessoEsternoNegato('In questo browser è già aperto un altro utente: esci e riapri il link dell\'invito.');
        }

        DB::transaction(function () use ($identita): void {
            $utente = Utente::query()->lockForUpdate()->find($identita['utente']);
            // Nel frattempo l'invito può essere stato usato, sostituito o ritirato
            if ($utente === null || ! $utente->invitoValido($identita['invito'])) {
                throw new AccessoEsternoNegato(self::INVITO_SCADUTO);
            }
            // Una password casuale prende il posto di quella di prima. Va salvata
            // da sola: cambiarla toglie i collegamenti
            $utente->forceFill(['password_hash' => Str::password(40), 'remember_token' => Str::random(60), ...Utente::invitoChiuso()])->save();
            // Salvato insieme al collegamento: l'avviso per email ne tiene conto
            $utente->senza_password = true;
            $this->accesso->collega($utente, $identita['sub'], $identita['email']);
        });

        return $this->entra($request, $identita);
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

    /** $daInvito: l'invito vale ancora, ma dal login non si può riprovare. */
    private function rifiutato(Request $request, AccessoEsternoNegato $e, bool $daInvito = false): RedirectResponse
    {
        $messaggio = $e->getMessage().($daInvito ? ' Per riprovare riapri il link dell\'invito ricevuto per email.' : '');

        return $request->user('web') !== null
            ? redirect()->route('profile.show')->with('error', $messaggio)
            : redirect()->route('login')->withErrors([$this->accesso->sigla() => $messaggio]);
    }

    /** @param  array{sub: string, email: string, sessione: array{issuer: string, sid: ?string}|null}  $identita */
    private function entra(Request $request, array $identita): RedirectResponse
    {
        $utente = $this->accesso->utente($identita['sub']);
        $motivo = $utente === null
            ? 'Questo account '.$this->accesso->nome().' non è collegato a nessun utente: '.(SoloSso::attivo() ? 'chiedi un invito all\'amministratore.' : 'entra con la password e collegalo dal tuo profilo.')
            : $utente->accessoNegato();
        if ($utente === null || $motivo !== null) {
            event(new Failed('web', $utente, ['email' => $utente->email ?? $identita['email']]));

            throw new AccessoEsternoNegato((string) $motivo);
        }

        $this->soloSso->segna($request, $utente, $this->accesso);
        $this->sessioni->daProvider($request, $utente, $identita['sessione']);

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
