<?php

namespace App\Settings;

/** Registro modifiche: per quanto tempo si conservano le attività. */
class RegistroSettings extends ImpostazioniAssociazione
{
    public const PREDEFINITI = 365;

    public const MINIMO = 90;

    /** Dieci anni, come le scritture contabili. */
    public const MASSIMO = 3650;

    public int $giorni;

    public static function group(): string
    {
        return 'registro';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['giorni' => max(self::MINIMO, min(self::MASSIMO, (int) ($valori['giorni'] ?? self::PREDEFINITI)))];
    }
}
