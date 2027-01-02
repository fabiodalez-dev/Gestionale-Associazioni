<?php

namespace App\Settings;

use Illuminate\Support\Facades\DB;

/**
 * Accesso di soci e account del sito (gli amministratori ne restano fuori).
 */
class AccessoSettings extends ImpostazioniAssociazione
{
    /** Se vero si può entrare con un link ricevuto via email, senza password. */
    public bool $link_email;

    /** Se vero i soci possono entrare con una passkey (#420). */
    public bool $passkey;

    /** Se vero i soci possono entrare con il provider OpenID Connect dell'installazione (#500). */
    public bool $oidc;

    public static function group(): string
    {
        return 'accesso';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return array_map(fn (mixed $valore): bool => filter_var($valore, FILTER_VALIDATE_BOOLEAN), [
            'link_email' => $valori['link_email'] ?? false,
            'passkey' => $valori['passkey'] ?? false,
            'oidc' => $valori['oidc'] ?? false,
        ]);
    }

    /** Vero se almeno un'associazione lo usa: l'area soci ha un accesso unico per tutte. */
    public static function daQualcheParte(string $voce): bool
    {
        return DB::table('settings')->whereNotNull('associazione_id')->where('group', self::group())->where('name', $voce)
            ->pluck('payload')->contains(fn ($valore) => json_decode((string) $valore) === true);
    }
}
