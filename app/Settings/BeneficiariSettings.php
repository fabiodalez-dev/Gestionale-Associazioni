<?php

namespace App\Settings;

/** Beneficiari e servizi erogati: spento finché l'associazione non lo sceglie. */
class BeneficiariSettings extends ImpostazioniAssociazione
{
    public bool $attivo;

    /** Solo un codice: nessun nome, recapito o nota nel gestionale. */
    public bool $solo_codice;

    public static function group(): string
    {
        return 'beneficiari';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'attivo' => filter_var($valori['attivo'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'solo_codice' => filter_var($valori['solo_codice'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
