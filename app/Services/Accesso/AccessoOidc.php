<?php

namespace App\Services\Accesso;

use App\Models\Utente;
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

    /** @api usato dalla vista profile/show */
    public function vale(Utente $utente): bool
    {
        return $this->collegato($utente) && hash_equals($this->issuer(), (string) $utente->oidc_issuer);
    }

    protected function indirizzo(array $attesa, bool $diNuovo): string
    {
        try {
            return $this->cliente->indirizzo($this->issuer(), $this->clientId(), route('oidc.ritorno'), $attesa['stato'], $attesa['nonce'], $attesa['verifica'], $diNuovo);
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
    protected function chiavi(string $sub): array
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
