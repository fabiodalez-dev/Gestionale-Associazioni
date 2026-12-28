<?php

namespace App\Services\Accesso;

use Illuminate\Support\Str;

/**
 * Accesso con Google Workspace (#210). Spento finché mancano credenziali o
 * domini (Impostazioni di sistema → Accesso con Google).
 */
class AccessoGoogle extends AccessoEsterno
{
    public function __construct(private readonly ClienteGoogle $cliente) {}

    public function sigla(): string
    {
        return 'google';
    }

    public function nome(): string
    {
        return 'Google';
    }

    /** @api usato dalle viste auth/login e profile/show */
    public function icona(): string
    {
        return 'bi-google';
    }

    /** Google non lo permette: il ritorno dice solo che la sessione Google è aperta. */
    public function chiedeDiNuovoLAccesso(): bool
    {
        return false;
    }

    public function attivo(): bool
    {
        return filled(config('services.google.client_id')) && $this->segreto() !== '' && $this->domini() !== [];
    }

    protected function credenziali(): array
    {
        return [(string) config('services.google.client_id'), $this->segreto()];
    }

    public function domini(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', Str::lower((string) config('services.google.domini'))))));
    }

    /** Il «code_verifier» lo tiene Socialite nella sessione. */
    protected function indirizzo(array $attesa, bool $diNuovo): string
    {
        $domini = $this->domini();

        return $this->cliente->indirizzo(
            (string) config('services.google.client_id'), $this->segreto(), $attesa['stato'], $attesa['nonce'],
            count($domini) === 1 ? $domini[0] : '*',
        );
    }

    protected function dichiarazioni(string $codice, string $verifica): array
    {
        return $this->cliente->dichiarazioni((string) config('services.google.client_id'), $this->segreto(), $codice);
    }

    protected function controlla(array $dati): void
    {
        // «hd» manca negli account personali, anche se l'email ha lo stesso dominio
        $dominio = $dati['hd'] ?? null;
        if (! is_string($dominio) || ! in_array(Str::lower($dominio), $this->domini(), true) || ($dati['email_verified'] ?? false) !== true) {
            throw new AccessoEsternoNegato('Questo account Google non appartiene a un dominio ammesso.');
        }
    }

    protected function chiavi(string $sub): array
    {
        return ['google_sub' => $sub];
    }

    private function segreto(): string
    {
        return (string) $this->decifra(config('services.google.client_secret'));
    }
}
