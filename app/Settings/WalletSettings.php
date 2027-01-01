<?php

namespace App\Settings;

use App\Support\OraItaliana;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Chiavi per la tessera in Google Wallet (service account) e Apple Wallet
 * (certificato Pass Type ID). Le chiavi private sono cifrate.
 */
class WalletSettings extends ImpostazioniAssociazione
{
    public string $google_emittente;

    public ?string $google_chiave_cifrata;

    public ?string $google_account;

    /** JSON con certificato, chiave privata e certificato intermedio Apple, in PEM. */
    public ?string $apple_chiavi_cifrate;

    /** Pass Type ID e Team ID, letti dal certificato. */
    public ?string $apple_pass;

    public ?string $apple_team;

    public ?string $apple_scade_il;

    public static function group(): string
    {
        return 'wallet';
    }

    public static function colonne(): array
    {
        return [];
    }

    public function google(): bool
    {
        return $this->google_emittente !== '' && $this->googleCredenziali() !== null;
    }

    public function apple(): bool
    {
        return $this->appleChiavi() !== null && $this->apple_scade_il > OraItaliana::oggi()->toDateString();
    }

    /**
     * @return array{client_email: string, private_key: string}|null
     */
    public function googleCredenziali(): ?array
    {
        $dati = self::decifra($this->google_chiave_cifrata);

        return isset($dati['client_email'], $dati['private_key']) ? ['client_email' => $dati['client_email'], 'private_key' => $dati['private_key']] : null;
    }

    /**
     * @return array{certificato: string, chiave: string, intermedio: string}|null
     */
    public function appleChiavi(): ?array
    {
        $dati = self::decifra($this->apple_chiavi_cifrate);

        return isset($dati['certificato'], $dati['chiave'], $dati['intermedio'])
            ? ['certificato' => $dati['certificato'], 'chiave' => $dati['chiave'], 'intermedio' => $dati['intermedio']]
            : null;
    }

    /**
     * @return array<string, string>
     */
    private static function decifra(?string $cifrato): array
    {
        if (blank($cifrato)) {
            return [];
        }
        try {
            $dati = json_decode(Crypt::decryptString((string) $cifrato), true);
        } catch (DecryptException) {
            return [];
        }

        return is_array($dati) ? array_filter($dati, is_string(...)) : [];
    }

    protected static function normalizza(array $valori): array
    {
        $testo = fn (string $k) => filled($valori[$k] ?? null) ? (string) $valori[$k] : null;

        return [
            'google_emittente' => $testo('google_emittente') ?? '',
            'google_chiave_cifrata' => $testo('google_chiave_cifrata'),
            'google_account' => $testo('google_account'),
            'apple_chiavi_cifrate' => $testo('apple_chiavi_cifrate'),
            'apple_pass' => $testo('apple_pass'),
            'apple_team' => $testo('apple_team'),
            'apple_scade_il' => $testo('apple_scade_il'),
        ];
    }
}
