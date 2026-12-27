<?php

namespace App\Settings;

/**
 * Rimborso dei chilometri ai volontari (#287): si può chiedere solo dopo che
 * l'organo sociale ha deliberato criteri e tariffa.
 */
class RimborsiVolontariSettings extends ImpostazioniAssociazione
{
    /** Tariffa più alta che si può scrivere, in euro al chilometro. */
    public const TARIFFA_MASSIMA = 2;

    /** Estremi della delibera; vuota = niente righe a chilometri. */
    public string $delibera_km;

    /** Euro al chilometro, null = non ancora scelta. */
    public ?float $tariffa_km;

    public static function group(): string
    {
        return 'rimborsi_volontari';
    }

    public static function colonne(): array
    {
        return [];
    }

    public function chilometriAttivi(): bool
    {
        return $this->delibera_km !== '' && $this->tariffa_km !== null;
    }

    protected static function normalizza(array $valori): array
    {
        $tariffa = is_numeric($valori['tariffa_km'] ?? null) ? round((float) $valori['tariffa_km'], 4) : 0.0;

        return [
            'delibera_km' => is_string($valori['delibera_km'] ?? null) ? mb_substr(trim($valori['delibera_km']), 0, 200) : '',
            'tariffa_km' => $tariffa > 0 && $tariffa <= self::TARIFFA_MASSIMA ? $tariffa : null,
        ];
    }
}
