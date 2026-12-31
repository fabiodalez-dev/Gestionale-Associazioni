<?php

namespace App\Settings;

/** Sostituzioni, scambi di turno e copertura assicurativa: spenti finché l'associazione non lo sceglie. */
class VolontariatoSettings extends ImpostazioniAssociazione
{
    public bool $sostituti;

    /** Ogni passaggio aspetta l'ok dell'organizzazione, non solo quelli delle mansioni con abilitazione. */
    public bool $approva_sostituti;

    /** I turni nuovi nascono con «solo chi è nel registro dei volontari». */
    public bool $copertura_turni;

    public static function group(): string
    {
        return 'volontariato';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'sostituti' => filter_var($valori['sostituti'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'approva_sostituti' => filter_var($valori['approva_sostituti'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'copertura_turni' => filter_var($valori['copertura_turni'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
