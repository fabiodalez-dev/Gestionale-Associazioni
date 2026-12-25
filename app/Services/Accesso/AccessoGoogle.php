<?php

namespace App\Services\Accesso;

use App\Models\Utente;
use App\Notifications\Auth\GoogleCollegatoUtente;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * Accesso degli operatori con Google Workspace (#210). Spento finché mancano
 * credenziali o domini (Impostazioni di sistema → Accesso con Google).
 *
 * L'utente si riconosce solo dal «sub» che ha collegato dal proprio profilo:
 * mai dall'email, che su Google può cambiare o passare a un'altra persona.
 */
class AccessoGoogle
{
    private const SESSIONE = 'accesso_google';

    private const MINUTI = 10;

    public function __construct(private readonly ClienteGoogle $cliente) {}

    public function attivo(): bool
    {
        return filled(config('services.google.client_id')) && $this->segreto() !== null && $this->domini() !== [];
    }

    /** @return list<string> */
    public function domini(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', Str::lower((string) config('services.google.domini'))))));
    }

    /** Indirizzo di Google; con $collega il ritorno collega l'account a quell'utente invece di entrare. */
    public function avvia(Request $request, ?Utente $collega = null): string
    {
        $stato = Str::random(40);
        $nonce = Str::random(40);
        $request->session()->put(self::SESSIONE, [
            'stato' => $stato,
            'nonce' => $nonce,
            'collega' => $collega?->id,
            'scade' => now()->addMinutes(self::MINUTI)->getTimestamp(),
        ]);
        $domini = $this->domini();

        return $this->cliente->indirizzo(
            (string) config('services.google.client_id'), (string) $this->segreto(), $stato, $nonce,
            count($domini) === 1 ? $domini[0] : '*',
        );
    }

    /**
     * Controlla il ritorno da Google. Ogni tentativo vale una volta sola.
     *
     * @return array{sub: string, email: string, collega: ?string}
     */
    public function identita(Request $request): array
    {
        $attesa = $request->session()->pull(self::SESSIONE);
        $stato = $request->query('state');
        if (! $this->attivo() || ! is_array($attesa) || ! is_string($stato)
            || ! hash_equals($attesa['stato'], $stato) || $attesa['scade'] < now()->getTimestamp()) {
            throw new AccessoGoogleNegato('La richiesta di accesso con Google è scaduta: riprova.');
        }

        $codice = $request->query('code');
        if ($request->query('error') !== null || ! is_string($codice) || $codice === '') {
            throw new AccessoGoogleNegato('Accesso con Google annullato.');
        }

        try {
            $dati = $this->cliente->dichiarazioni((string) config('services.google.client_id'), (string) $this->segreto(), $codice);
        } catch (Throwable $e) {
            report($e);

            throw new AccessoGoogleNegato('Google non ha confermato l\'accesso: riprova tra poco o usa la password.');
        }

        $sub = $dati['sub'] ?? null;
        $nonce = $dati['nonce'] ?? null;
        if (! is_string($sub) || $sub === '' || ! is_string($nonce) || ! hash_equals($attesa['nonce'], $nonce)) {
            throw new AccessoGoogleNegato('La risposta di Google non è valida: riprova.');
        }

        // «hd» manca negli account personali, anche se l'email ha lo stesso dominio
        $dominio = $dati['hd'] ?? null;
        if (! is_string($dominio) || ! in_array(Str::lower($dominio), $this->domini(), true) || ($dati['email_verified'] ?? false) !== true) {
            throw new AccessoGoogleNegato('Questo account Google non appartiene a un dominio ammesso.');
        }

        return ['sub' => $sub, 'email' => Str::limit((string) ($dati['email'] ?? ''), 255, ''), 'collega' => $attesa['collega']];
    }

    public function utente(string $sub): ?Utente
    {
        $utente = Utente::query()->where('google_sub', $sub)->first();

        // Il database confronta senza distinguere le maiuscole
        return $utente !== null && hash_equals((string) $utente->google_sub, $sub) ? $utente : null;
    }

    public function collega(Utente $utente, string $sub, string $email): void
    {
        try {
            $utente->forceFill(['google_sub' => $sub, 'google_email' => $email])->save();
        } catch (UniqueConstraintViolationException) {
            throw new AccessoGoogleNegato('Questo account Google è già collegato a un altro utente.');
        }

        // L'avviso non deve far fallire il collegamento, già salvato
        rescue(fn () => $utente->notify(new GoogleCollegatoUtente($email)));
        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log('Collegato un account Google per l\'accesso');
    }

    public function scollega(Utente $utente): void
    {
        $utente->forceFill(['google_sub' => null, 'google_email' => null])->save();

        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log('Scollegato l\'account Google per l\'accesso');
    }

    private function segreto(): ?string
    {
        try {
            $segreto = config('services.google.client_secret');

            return filled($segreto) ? Crypt::decryptString((string) $segreto) : null;
        } catch (DecryptException) {
            // Scritto a mano nel .env, o APP_KEY cambiata: va reinserito
            return null;
        }
    }
}
