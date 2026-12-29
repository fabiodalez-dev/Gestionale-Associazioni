<?php

namespace App\Settings;

/** «Scrivi alla segreteria» nelle pagine dei soci. */
class SegreteriaSettings extends ImpostazioniAssociazione
{
    public bool $attiva;

    /** Orari, tempi di risposta: mostrato sopra il modulo. */
    public ?string $istruzioni;

    public static function group(): string
    {
        return 'segreteria';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'attiva' => filter_var($valori['attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'istruzioni' => filled($valori['istruzioni'] ?? null) ? (string) $valori['istruzioni'] : null,
        ];
    }
}
