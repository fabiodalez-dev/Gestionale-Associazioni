<?php

namespace App\Services\Accesso;

use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Accesso con il provider OpenID Connect dell'organizzazione (#304): Keycloak,
 * Authentik, Authelia, Zitadel… Uno per installazione, spento finché mancano
 * issuer o ID client (Impostazioni di sistema → Accesso OpenID Connect).
 */
class AccessoOidc extends AccessoEsterno
{
    public function __construct(private readonly ClienteOidc $cliente) {}

    public function sigla(): string
    {
        return 'oidc';
    }

    public function nome(): string
    {
        return trim((string) config('services.oidc.nome')) ?: 'Single Sign-On';
    }

    /** @api usato dalle viste auth/login e profile/show */
    public function icona(): string
    {
        return 'bi-shield-lock';
    }

    public function chiedeDiNuovoLAccesso(): bool
    {
        return true;
    }

    public function attivo(): bool
    {
        // Un segreto che non si legge spegne l'accesso: senza, si passerebbe da client pubblico
        return str_starts_with($this->issuer(), 'https://') && $this->clientId() !== '' && $this->segreto() !== false;
    }

    protected function credenziali(): array
    {
        return [$this->issuer(), $this->clientId(), (string) $this->segreto()];
    }

    /** @return list<string> gruppi ammessi, con le maiuscole; vuoto = entrano tutti gli account collegati */
    private function gruppi(): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', (string) config('services.oidc.gruppi'))), fn (string $g): bool => $g !== '')));
    }

    /** Nome della dichiarazione dell'ID token con i gruppi. */
    private function dichiarazioneGruppi(): string
    {
        return trim((string) config('services.oidc.dichiarazione_gruppi')) ?: 'groups';
    }

    private function scope(): string
    {
        return implode(' ', array_unique(['openid', 'email', ...preg_split('/[\s,]+/', (string) config('services.oidc.scope'), -1, PREG_SPLIT_NO_EMPTY) ?: []]));
    }

    public function configurazione(): array
    {
        return parent::configurazione() + ['filtro' => ['gruppi' => $this->gruppi(), 'dichiarazione' => $this->dichiarazioneGruppi(), 'scope' => $this->scope()]];
    }

    /**
     * Qui un elenco vuoto vuol dire «entrano tutti», al contrario dei domini di
     * Google: si può svuotare o allungare, ma accendere il filtro, togliere un
     * gruppo o cambiare la dichiarazione può chiudere fuori chi entrava. Uno
     * scope che il provider non conosce blocca l'accesso a tutti.
     */
    public function comeAllora(array $prima): bool
    {
        $allora = $prima['filtro'] ?? ['gruppi' => [], 'dichiarazione' => 'groups', 'scope' => 'openid email'];
        $gruppi = $this->gruppi();

        return parent::comeAllora($prima) && $allora['scope'] === $this->scope() && ($gruppi === [] || (
            $allora['gruppi'] !== []
            && array_diff($allora['gruppi'], $gruppi) === []
            && $allora['dichiarazione'] === $this->dichiarazioneGruppi()
        ));
    }

    /** Se c'è un filtro, il provider deve dichiarare almeno uno dei gruppi ammessi. */
    protected function controlla(array $dati): void
    {
        $ammessi = $this->gruppi();
        if ($ammessi === []) {
            return;
        }
        $dichiarazione = $this->dichiarazioneGruppi();
        $valore = $dati[$dichiarazione] ?? null;
        $gruppi = is_object($valore) ? $this->ruoliZitadel($valore) : $valore;
        if (! is_array($gruppi) || ! array_is_list($gruppi)) {
            // Non è un account da rifiutare, è il provider che non manda i gruppi
            Log::warning('Accesso OpenID Connect: nell\'ID token la dichiarazione «'.$dichiarazione.'» con i gruppi '.($valore === null ? 'manca' : 'non è un elenco').'. Controlla la configurazione del provider o OIDC_LOGIN_SCOPES. Zitadel non la manda a chi non ha nessun ruolo.');

            throw new AccessoEsternoMalConfigurato($this->nome().' non dice di quali gruppi fai parte: o non ne hai nessuno, o chi gestisce il server deve controllare la configurazione.');
        }
        if (! array_any($gruppi, fn (mixed $g): bool => is_string($g) && in_array($g, $ammessi, true))) {
            throw new AccessoEsternoNegato('Il tuo account '.$this->nome().' non è in un gruppo che può entrare nel gestionale.');
        }
    }

    /**
     * I ruoli di Zitadel non sono un elenco: {"ruolo": {"id organizzazione": "dominio"}}.
     *
     * @return list<string>|null null se è un oggetto fatto in un altro modo
     */
    private function ruoliZitadel(object $ruoli): ?array
    {
        $ruoli = (array) $ruoli;
        $riconosciuti = array_all($ruoli, fn (mixed $organizzazioni): bool => is_object($organizzazioni)
            && (array) $organizzazioni !== [] && array_all((array) $organizzazioni, fn (mixed $dominio): bool => is_string($dominio)));

        // PHP trasforma in numero una chiave come «123»
        return $riconosciuti ? array_map(strval(...), array_keys($ruoli)) : null;
    }

    /** @api usato dalla vista profile/show */
    public function vale(Utente|Socio $utente): bool
    {
        return $this->collegato($utente) && hash_equals($this->issuer(), (string) $utente->oidc_issuer);
    }

    protected function indirizzo(array $attesa, bool $diNuovo): string
    {
        try {
            return $this->cliente->indirizzo($this->issuer(), $this->clientId(), route('oidc.ritorno'), $attesa['stato'], $attesa['nonce'], $attesa['verifica'], $this->scope(), $diNuovo);
        } catch (Throwable $e) {
            report($e);

            throw new AccessoEsternoNegato($this->nome().' non risponde: riprova tra poco.');
        }
    }

    protected function dichiarazioni(string $codice, string $verifica): array
    {
        return $this->cliente->dichiarazioni($this->issuer(), $this->clientId(), $this->segreto() ?: null, route('oidc.ritorno'), $codice, $verifica);
    }

    /**
     * L'avviso di uscita mandato dal provider, verificato.
     *
     * @return array{iss: string, jti: string, sub: ?string, sid: ?string}
     */
    public function uscita(string $token): array
    {
        return $this->cliente->uscita($token, $this->issuer(), $this->clientId());
    }

    protected function sessioneRemota(array $dati): array
    {
        $sid = $dati['sid'] ?? null;

        return ['issuer' => $this->issuer(), 'sid' => is_string($sid) && $sid !== '' && strlen($sid) <= 255 ? $sid : null];
    }

    /** L'issuer conta quanto il «sub»: con un altro provider i vecchi collegamenti non valgono. */
    public function chiavi(string $sub): array
    {
        return ['oidc_issuer' => $this->issuer(), 'oidc_sub' => $sub];
    }

    private function issuer(): string
    {
        return trim((string) config('services.oidc.issuer'));
    }

    private function clientId(): string
    {
        return trim((string) config('services.oidc.client_id'));
    }

    private function segreto(): string|false|null
    {
        return $this->decifra(config('services.oidc.client_secret'));
    }
}
