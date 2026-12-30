<?php

namespace App\Services\Accesso;

use App\Mail\PasskeyAggiuntaMail;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use App\Settings\AccessoSettings;
use App\Support\Dispositivo;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Accesso dei soci con una passkey: impronta, volto o chiave hardware (#420).
 * È un modo in più per entrare, non sostituisce la password: chi non ne ha una
 * non entra, e cambiandola si tolgono tutte le passkey. La crittografia è di
 * laravel/passkeys; qui ci sono le regole dell'area soci.
 */
class PasskeySoci
{
    public const MASSIMO = 10;

    /** Secondi per rispondere a una richiesta: poi ne serve una nuova. */
    private const SECONDI = 120;

    /** Minuti in cui vale la conferma dell'identità. */
    private const MINUTI_CONFERMA = 10;

    private const REGISTRAZIONE = 'passkey_soci.registrazione';

    private const ACCESSO = 'passkey_soci.accesso';

    private const CONFERMA = 'passkey_soci.conferma';

    /** I browser le permettono solo in HTTPS, o in prova su localhost, e mai su un indirizzo IP. */
    public static function disponibili(): bool
    {
        $url = parse_url(self::indirizzo());
        $host = $url['host'] ?? '';

        return $host !== '' && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false && (($url['scheme'] ?? '') === 'https' || $host === 'localhost');
    }

    /** Se la pagina di accesso, unica per tutte le associazioni, mostra il pulsante. */
    public static function daQualcheParte(): bool
    {
        return self::disponibili() && AccessoSettings::daQualcheParte('passkey');
    }

    public static function attive(?Associazione $associazione): bool
    {
        return self::disponibili() && ($associazione?->impostazioni(AccessoSettings::class)->passkey ?? false);
    }

    /**
     * L'indirizzo a cui sono legate: aperto con un altro nome, il browser le rifiuterebbe.
     *
     * @api usata dalle viste
     */
    public static function origine(): string
    {
        $url = parse_url(self::indirizzo());

        return ($url['scheme'] ?? '').'://'.($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /**
     * Prima di aggiungerne o toglierne una: chi trova una sessione aperta non
     * deve poterci aggiungere il proprio telefono.
     */
    public function confermato(Request $request, Socio $socio, ?string $password = null): bool
    {
        if (filled($password) && Hash::check($password, (string) $socio->password_hash)) {
            $this->conferma($request, $socio);
        }
        $fatta = $request->session()->get(self::CONFERMA);

        return is_array($fatta) && $fatta['socio'] === $socio->id && $fatta['quando'] > now()->subMinutes(self::MINUTI_CONFERMA)->getTimestamp();
    }

    /** Ha appena provato chi è: con la password, con il link via email o con una passkey. */
    public function conferma(Request $request, Socio $socio): void
    {
        $request->session()->put(self::CONFERMA, ['socio' => $socio->id, 'quando' => now()->getTimestamp()]);
    }

    /** @return array<string, mixed> per navigator.credentials.create() */
    public function perRegistrare(Request $request, Socio $socio): array
    {
        $this->controllaMassimo($socio);
        $opzioni = app(OpzioniPasskeySocio::class)($socio);
        $this->ricorda($request, self::REGISTRAZIONE, $opzioni, $socio->id);

        return WebAuthn::toBrowserArray($opzioni);
    }

    /** @param  array<string, mixed>  $credenziale */
    public function registra(Request $request, Socio $socio, array $credenziale, ?string $nome): Passkey
    {
        $opzioni = $this->ripresa($request, self::REGISTRAZIONE, PublicKeyCredentialCreationOptions::class, $socio->id);
        $this->controllaMassimo($socio);
        try {
            $passkey = app(StorePasskey::class)($socio, $nome ?? Dispositivo::descrizione($request->userAgent()), $this->leggi($credenziale), $opzioni);
        } catch (ValidationException|UniqueConstraintViolationException) {
            throw $this->errore('Il dispositivo non ha creato la passkey: riprova.');
        }
        // L'avviso non deve far fallire la registrazione, già salvata
        rescue(fn () => TenantNotificationMailer::avvisa($socio, new PasskeyAggiuntaMail($socio, (string) $passkey->getAttribute('name'))));

        return $passkey;
    }

    /** @return array<string, mixed> per navigator.credentials.get() */
    public function perEntrare(Request $request): array
    {
        $opzioni = app(GenerateVerificationOptions::class)();
        $this->ricorda($request, self::ACCESSO, $opzioni);

        return WebAuthn::toBrowserArray($opzioni);
    }

    /** @param  array<string, mixed>  $credenziale */
    public function entra(Request $request, array $credenziale): Socio
    {
        $opzioni = $this->ripresa($request, self::ACCESSO, PublicKeyCredentialRequestOptions::class);
        try {
            $trovato = app(VerifyPasskey::class)($this->leggi($credenziale), $opzioni)->user()->first();
            $socio = $trovato instanceof Socio ? $trovato : null;
        } catch (ValidationException) {
            $socio = null;
        }
        if ($socio === null || ! $socio->puoAccedereAreaSoci() || ! self::attive($socio->associazione)) {
            event(new Failed('socio', $socio, []));

            throw $this->errore('Non riesco a farti entrare con questa passkey: usa email e password.');
        }
        auth('socio')->login($socio);
        $request->session()->regenerate();
        $this->conferma($request, $socio);

        return $socio;
    }

    private static function indirizzo(): string
    {
        return (string) config('passkeys.allowed_origins.0');
    }

    private function controllaMassimo(Socio $socio): void
    {
        if ($socio->passkeys()->count() >= self::MASSIMO) {
            throw $this->errore('Hai già '.self::MASSIMO.' passkey: togline una che non usi più.');
        }
    }

    private function ricorda(Request $request, string $chiave, PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $opzioni, ?string $socioId = null): void
    {
        $request->session()->put($chiave, ['opzioni' => WebAuthn::toJson($opzioni), 'socio' => $socioId, 'scade' => now()->addSeconds(self::SECONDI)->getTimestamp()]);
    }

    /**
     * Ogni richiesta vale una volta sola.
     *
     * @template T of object
     *
     * @param  class-string<T>  $classe
     * @return T
     */
    private function ripresa(Request $request, string $chiave, string $classe, ?string $socioId = null): object
    {
        $salvata = $request->session()->pull($chiave);
        if (! is_array($salvata) || $salvata['scade'] < now()->getTimestamp() || $salvata['socio'] !== $socioId) {
            throw $this->errore('È passato troppo tempo: riprova.');
        }

        return WebAuthn::fromJson($salvata['opzioni'], $classe);
    }

    /** @param  array<string, mixed>  $credenziale */
    private function leggi(array $credenziale): PublicKeyCredential
    {
        try {
            return WebAuthn::fromJson((string) json_encode($credenziale), PublicKeyCredential::class);
        } catch (Throwable) {
            throw $this->errore('Il dispositivo ha mandato una risposta che non riconosco.');
        }
    }

    private function errore(string $messaggio): ValidationException
    {
        return ValidationException::withMessages(['passkey' => $messaggio]);
    }
}
