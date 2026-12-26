<?php

namespace App\Settings;

/** Testi dell'associazione e prese visione. */
class TestiSettings extends ImpostazioniAssociazione
{
    /** Se il testo di un consenso facoltativo cambia, richiederlo a chi aveva già risposto. */
    public bool $richiedi_consensi;

    public static function group(): string
    {
        return 'testi';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['richiedi_consensi' => filter_var($valori['richiedi_consensi'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
