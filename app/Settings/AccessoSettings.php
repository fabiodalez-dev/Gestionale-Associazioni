<?php

namespace App\Settings;

/**
 * Accesso di soci e account del sito (gli amministratori ne restano fuori).
 */
class AccessoSettings extends ImpostazioniAssociazione
{
    /** Se vero si può entrare con un link ricevuto via email, senza password. */
    public bool $link_email;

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
        return ['link_email' => filter_var($valori['link_email'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
