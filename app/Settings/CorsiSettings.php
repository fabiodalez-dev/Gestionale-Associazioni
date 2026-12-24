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

    /** L'istruttore collegato a un socio vede in area soci le sue lezioni e fa l'appello. */
    public bool $area_istruttori;

    /** Scheda riservata dei minori: la compila il tutore dal suo account. */
    public bool $schede_minori;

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
        return [
            'attivi' => filter_var($valori['attivi'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'area_istruttori' => filter_var($valori['area_istruttori'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'schede_minori' => filter_var($valori['schede_minori'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
