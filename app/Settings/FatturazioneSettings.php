<?php

namespace App\Settings;

/**
 * Dati dell'associazione per le fatture elettroniche. Il codice del regime
 * fiscale lo sceglie l'associazione con il consulente: per la legge 398/1991
 * le specifiche tecniche non ne prevedono uno dedicato.
 */
class FatturazioneSettings extends ImpostazioniAssociazione
{
    /** @var array<string, string> */
    public const REGIMI = [
        'RF01' => 'RF01, ordinario',
        'RF18' => 'RF18, altro',
        'RF19' => 'RF19, forfetario',
        'RF21' => 'RF21, forfetario ETS (art. 86 D.Lgs. 117/2017), dall\'11 gennaio 2027',
    ];

    public string $regime_fiscale;

    /** IBAN stampato sulle fatture; vuoto = nessun dato di pagamento. */
    public string $iban;

    public static function group(): string
    {
        return 'fatturazione';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $regime = $valori['regime_fiscale'] ?? null;

        return [
            'regime_fiscale' => is_string($regime) && isset(self::REGIMI[$regime]) ? $regime : 'RF01',
            'iban' => strtoupper((string) preg_replace('/\s+/', '', is_string($valori['iban'] ?? null) ? $valori['iban'] : '')),
        ];
    }
}
