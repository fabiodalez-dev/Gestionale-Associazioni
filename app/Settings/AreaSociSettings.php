<?php

namespace App\Settings;

/** Come si presenta l'area riservata dei soci. */
class AreaSociSettings extends ImpostazioniAssociazione
{
    /** Quattro pulsanti grandi e il resto sotto «Altro». */
    public bool $vista_semplice;

    public static function group(): string
    {
        return 'area_soci';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['vista_semplice' => filter_var($valori['vista_semplice'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
