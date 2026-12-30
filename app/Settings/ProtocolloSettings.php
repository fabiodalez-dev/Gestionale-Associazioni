<?php

namespace App\Settings;

/** Protocollo della corrispondenza. */
class ProtocolloSettings extends ImpostazioniAssociazione
{
    /** Un'email sette giorni prima di ogni termine di risposta. */
    public bool $promemoria;

    public static function group(): string
    {
        return 'protocollo';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['promemoria' => filter_var($valori['promemoria'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }
}
