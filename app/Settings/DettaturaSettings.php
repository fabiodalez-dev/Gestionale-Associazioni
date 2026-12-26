<?php

namespace App\Settings;

/** Dettatura vocale nei testi lunghi del pannello: spenta finché l'amministratore non la accende. */
class DettaturaSettings extends ImpostazioniAssociazione
{
    public bool $attiva;

    public static function group(): string
    {
        return 'dettatura';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['attiva' => filter_var($valori['attiva'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
