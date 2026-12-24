<?php

namespace App\Settings;

/**
 * Corsi e laboratori per chi non è un'associazione sportiva. Con la modalità
 * ASD/SSD i corsi sono sempre accesi: si legge Associazione::corsi(). Le
 * opzioni dei carnet restano in AsdSettings, uguali nei due casi.
 */
class CorsiSettings extends ImpostazioniAssociazione
{
    public bool $attivi;

    public static function group(): string
    {
        return 'corsi';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['attivi' => filter_var($valori['attivi'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
