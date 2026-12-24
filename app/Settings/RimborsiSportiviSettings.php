<?php

namespace App\Settings;

/** Rimborsi forfettari dei volontari sportivi: servono la delibera e l'elenco delle attività ammesse. */
class RimborsiSportiviSettings extends ImpostazioniAssociazione
{
    /** Estremi della delibera; vuota = rimborsi forfettari non utilizzabili. */
    public string $delibera;

    public string $attivita;

    /** @var array<string, string> Trimestri già comunicati al Registro ("2026-4") e impronta di quanto è stato comunicato. */
    public array $comunicati;

    public static function group(): string
    {
        return 'rimborsi_sportivi';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $testo = fn (string $campo, int $massimo): string => is_string($valori[$campo] ?? null) ? mb_substr(trim($valori[$campo]), 0, $massimo) : '';
        $comunicati = is_array($valori['comunicati'] ?? null) ? $valori['comunicati'] : [];

        return [
            'delibera' => $testo('delibera', 200),
            'attivita' => $testo('attivita', 2000),
            'comunicati' => array_filter($comunicati, fn ($impronta, $trimestre) => is_string($impronta) && preg_match('/^\d{4}-[1-4]$/', (string) $trimestre) === 1, ARRAY_FILTER_USE_BOTH),
        ];
    }
}
