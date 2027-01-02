<?php

namespace App\Services\Accesso;

use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Auth\AccountCollegatoUtente;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * Accesso degli operatori con un servizio esterno. Le regole valgono per tutti:
 * l'utente si riconosce solo dal «sub» che ha collegato dal proprio profilo,
 * mai dall'email, che può cambiare o passare a un'altra persona.
 */
abstract class AccessoEsterno
{
    /** Azioni nate nell'area soci (OidcSoci): al ritorno non aprono mai il pannello. */
    public const SOCIO_ENTRA = 'socio';

    public const SOCIO_COLLEGA = 'socio-collega';

    private const MINUTI = 10;

    /** Sigla nelle rotte, nella sessione, nei limiti e nelle colonne di `utenti`. */
    abstract public function sigla(): string;

    /** Nome mostrato alle persone. */
    abstract public function nome(): string;

    /** Icona di Bootstrap Icons, usata dalle viste. */
    abstract public function icona(): string;

    abstract public function attivo(): bool;

    /**
     * Le credenziali di adesso, per accorgersi se cambiano dopo una prova.
     *
     * @return list<string>
     */
    abstract protected function credenziali(): array;

    /** @return list<string> domini ammessi; vuoto se il servizio non ne ha */
    public function domini(): array
    {
        return [];
    }

    /**
     * Com'è configurato adesso, senza segreti in chiaro.
     *
     * @return array{credenziali: string, domini: list<string>, filtro?: array{gruppi: list<string>, dichiarazione: string, scope: string}}
     */
    public function configurazione(): array
    {
        return [
            'credenziali' => hash_hmac('sha256', (string) json_encode($this->credenziali()), (string) config('app.key')),
            'domini' => $this->domini(),
        ];
    }

    /**
     * Se chi entrava con quella configurazione entra ancora: stesse credenziali
     * e nessun dominio tolto.
     *
     * @param  array{credenziali: string, domini: list<string>, filtro?: array{gruppi: list<string>, dichiarazione: string, scope: string}}  $prima
     */
    public function comeAllora(array $prima): bool
    {
        $adesso = $this->configurazione();

        return hash_equals($prima['credenziali'], $adesso['credenziali']) && array_diff($prima['domini'], $adesso['domini']) === [];
    }

    /**
     * Pagina del servizio a cui mandare la persona.
     *
     * @param  array{stato: string, nonce: string, verifica: string}  $attesa
     * @param  bool  $diNuovo  chiede di rifare l'accesso anche a chi è già entrato nel servizio
     */
    abstract protected function indirizzo(array $attesa, bool $diNuovo): string;

    /**
     * Scambia il codice con le dichiarazioni firmate dal servizio.
     *
     * @return array<string, mixed>
     */
    abstract protected function dichiarazioni(string $codice, string $verifica): array;

    /**
     * Colonne di `utenti` che identificano l'account.
     *
     * @return array<string, string>
     */
    abstract protected function chiavi(string $sub): array;

    /**
     * Controlli propri del servizio sulle dichiarazioni già verificate.
     *
     * @param  array<string, mixed>  $dati
     */
    protected function controlla(array $dati): void {}

    /**
     * La sessione presso il servizio, se il servizio può poi avvisarci che è finita.
     *
     * @param  array<string, mixed>  $dati
     * @return array{issuer: string, sid: ?string}|null
     */
    protected function sessioneRemota(array $dati): ?array
    {
        return null;
    }

    /**
     * Indirizzo del servizio. $azione dice che cosa fare al ritorno per
     * $utente, invece di entrare: «collega», «conferma» o «invito» (con il
     * nonce del link ricevuto per email), o una di quelle dei soci (in $invito
     * l'impronta della scheda da collegare).
     */
    public function avvia(Request $request, ?string $azione = null, Utente|Socio|null $utente = null, ?string $invito = null): string
    {
        $attesa = ['stato' => Str::random(40), 'nonce' => Str::random(40), 'verifica' => Str::random(64)];
        $indirizzo = $this->indirizzo($attesa, $azione === 'conferma');
        $request->session()->put($this->sessione(), $attesa + [
            'azione' => $azione,
            'utente' => $utente?->id,
            'invito' => $invito,
            'inizio' => now()->getTimestamp(),
            'scade' => now()->addMinutes(self::MINUTI)->getTimestamp(),
        ]);

        return $indirizzo;
    }

    /**
     * Controlla il ritorno dal servizio. Ogni tentativo vale una volta sola, ma
     * il ritorno di un'altra scheda non consuma quello in corso.
     *
     * @return array{sub: string, email: string, azione: ?string, utente: ?string, invito: ?string, sessione: array{issuer: string, sid: ?string}|null}
     */
    public function identita(Request $request): array
    {
        $attesa = $request->session()->get($this->sessione());
        $stato = $request->query('state');
        $suo = is_array($attesa) && is_string($stato) && hash_equals($attesa['stato'], $stato);
        if ($suo) {
            $request->session()->forget($this->sessione());
        }
        if (! $this->attivo() || ! $suo || $attesa['scade'] < now()->getTimestamp()) {
            throw new AccessoEsternoNegato('La richiesta di accesso con '.$this->nome().' è scaduta: riprova.');
        }

        $codice = $request->query('code');
        if ($request->query('error') !== null || ! is_string($codice) || $codice === '') {
            throw new AccessoEsternoNegato('Accesso con '.$this->nome().' annullato.');
        }

        try {
            $dati = $this->dichiarazioni($codice, $attesa['verifica']);
        } catch (Throwable $e) {
            report($e);

            throw new AccessoEsternoNegato($this->nome().' non ha confermato l\'accesso: riprova tra poco.');
        }

        $sub = $dati['sub'] ?? null;
        $nonce = $dati['nonce'] ?? null;
        if (! is_string($sub) || $sub === '' || strlen($sub) > 255 || ! is_string($nonce) || ! hash_equals($attesa['nonce'], $nonce)) {
            throw new AccessoEsternoNegato('La risposta di '.$this->nome().' non è valida: riprova.');
        }
        $email = is_string($dati['email'] ?? null) ? Str::limit($dati['email'], 255, '') : '';
        try {
            // Gruppi e domini dicono chi dello staff può entrare: un socio vale per il suo collegamento
            if (! self::deiSoci($attesa['azione'])) {
                $this->controlla($dati);
            }
        } catch (AccessoEsternoMalConfigurato $e) {
            throw $e; // Fail2ban non deve bloccare chi entra per una dichiarazione che manca
        } catch (AccessoEsternoNegato $e) {
            throw new AccessoEsternoNonAmmesso($e->getMessage(), $sub, $email);
        }
        if ($attesa['azione'] === 'conferma' && $this->chiedeDiNuovoLAccesso() && ! $this->accessoRifatto($dati, $attesa['inizio'])) {
            throw new AccessoEsternoNegato($this->nome().' non ha confermato di averti chiesto di nuovo l\'accesso: riprova.');
        }

        return ['sub' => $sub, 'email' => $email, 'azione' => $attesa['azione'], 'utente' => $attesa['utente'], 'invito' => $attesa['invito'], 'sessione' => $this->sessioneRemota($dati)];
    }

    /** Che cosa si stava facendo: va letto prima di identita(), che chiude la richiesta. */
    public function azioneInCorso(Request $request): ?string
    {
        $attesa = $request->session()->get($this->sessione());

        return is_array($attesa) ? $attesa['azione'] : null;
    }

    /** Se c'è una richiesta che aspetta il ritorno dal servizio. */
    public function inCorso(Request $request): bool
    {
        return is_array($request->session()->get($this->sessione()));
    }

    public static function deiSoci(?string $azione): bool
    {
        return in_array($azione, [self::SOCIO_ENTRA, self::SOCIO_COLLEGA], true);
    }

    public function utente(string $sub): ?Utente
    {
        $chiavi = $this->chiavi($sub);
        $utente = Utente::query()->where($chiavi)->first();
        foreach ($chiavi as $colonna => $valore) {
            // Il database può non distinguere le maiuscole e gli spazi in fondo
            if ($utente === null || ! hash_equals((string) $utente->getAttribute($colonna), $valore)) {
                return null;
            }
        }

        return $utente;
    }

    public function collegato(Utente|Socio $utente): bool
    {
        return $utente->getAttribute($this->sigla().'_sub') !== null;
    }

    /** Se il servizio sa chiedere di rifare l'accesso, e dimostra che è successo. */
    abstract public function chiedeDiNuovoLAccesso(): bool;

    /** Falso se l'account collegato non è del servizio configurato adesso. */
    public function vale(Utente $utente): bool
    {
        return $this->collegato($utente);
    }

    public function email(Utente $utente): ?string
    {
        return $utente->getAttribute($this->sigla().'_email');
    }

    public function collega(Utente $utente, string $sub, string $email): void
    {
        try {
            $this->scrivi($utente, $this->chiavi($sub) + [$this->sigla().'_email' => $email !== '' ? $email : null]);
        } catch (UniqueConstraintViolationException) {
            throw new AccessoEsternoNegato('Questo account '.$this->nome().' è già collegato a un altro utente.');
        }

        // L'avviso non deve far fallire il collegamento, già salvato
        rescue(fn () => $utente->notify(new AccountCollegatoUtente($this->nome(), $email)));
        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log('Collegato un account '.$this->nome().' per l\'accesso');
    }

    public function scollega(Utente $utente): void
    {
        $this->scrivi($utente, array_fill_keys([...array_keys($this->chiavi('')), $this->sigla().'_email'], null));

        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log('Scollegato l\'account '.$this->nome().' per l\'accesso');
    }

    /**
     * «auth_time» dice quando la persona ha davvero fatto l'accesso: lo stesso
     * «sub» dimostrerebbe solo che la sessione sul provider è ancora aperta.
     *
     * @param  array<string, mixed>  $dati
     */
    private function accessoRifatto(array $dati, int $inizio): bool
    {
        $quando = $dati['auth_time'] ?? null;

        return is_int($quando) && $quando >= $inizio - 60;
    }

    /** Il segreto in chiaro, null se non c'è, false se non si riesce a leggere. */
    protected function decifra(mixed $segreto): string|false|null
    {
        try {
            return filled($segreto) ? Crypt::decryptString((string) $segreto) : null;
        } catch (DecryptException) {
            // Scritto a mano nel .env, o APP_KEY cambiata: va reinserito
            return false;
        }
    }

    /** @param  array<string, ?string>  $colonne */
    private function scrivi(Utente $utente, array $colonne): void
    {
        foreach ($colonne as $colonna => $valore) {
            $utente->setAttribute($colonna, $valore);
        }
        $utente->save();
    }

    private function sessione(): string
    {
        return 'accesso_'.$this->sigla();
    }
}
