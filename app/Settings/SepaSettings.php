<?php

namespace App\Settings;

/**
 * Dati per gli addebiti SEPA. L'identificativo del creditore lo assegna la
 * banca con il contratto SDD; il conto è l'IBAN dell'associazione
 * (FatturazioneSettings).
 */
class SepaSettings extends ImpostazioniAssociazione
{
    /** Versioni ISO 20022 del file: quella accettata la dice la banca. */
    public const VERSIONI = [
        'pain.008.001.08' => 'pain.008.001.08 (attuale)',
        'pain.008.001.02' => 'pain.008.001.02 (precedente)',
    ];

    public string $creditore;

    public string $versione;

    public static function group(): string
    {
        return 'sepa';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $versione = $valori['versione'] ?? null;

        return [
            'creditore' => strtoupper((string) preg_replace('/\s+/', '', is_string($valori['creditore'] ?? null) ? $valori['creditore'] : '')),
            'versione' => is_string($versione) && isset(self::VERSIONI[$versione]) ? $versione : 'pain.008.001.08',
        ];
    }
}
