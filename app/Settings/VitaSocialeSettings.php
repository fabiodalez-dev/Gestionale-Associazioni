<?php

namespace App\Settings;

/** Elenco dei soci che non si vedono da un po'. */
class VitaSocialeSettings extends ImpostazioniAssociazione
{
    public bool $soci_lontani;

    /** Passaggi in auto fra chi va allo stesso evento o alla stessa gara. */
    public bool $passaggi;

    public static function group(): string
    {
        return 'vita_sociale';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'soci_lontani' => filter_var($valori['soci_lontani'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'passaggi' => filter_var($valori['passaggi'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
