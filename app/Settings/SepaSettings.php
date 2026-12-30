<?php

namespace App\Settings;

/**
 * Dati per addebiti e bonifici SEPA. L'identificativo del creditore lo assegna la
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

    public const VERSIONI_BONIFICI = [
        'pain.001.001.09' => 'pain.001.001.09 (attuale)',
        'pain.001.001.03' => 'pain.001.001.03 (precedente)',
    ];

    public string $creditore;

    public string $versione;

    public string $versione_bonifici;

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
        $bonifici = $valori['versione_bonifici'] ?? null;

        return [
            'creditore' => strtoupper((string) preg_replace('/\s+/', '', is_string($valori['creditore'] ?? null) ? $valori['creditore'] : '')),
            'versione' => is_string($versione) && isset(self::VERSIONI[$versione]) ? $versione : 'pain.008.001.08',
            'versione_bonifici' => is_string($bonifici) && isset(self::VERSIONI_BONIFICI[$bonifici]) ? $bonifici : 'pain.001.001.09',
        ];
    }
}
