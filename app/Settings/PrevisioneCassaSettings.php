<?php

namespace App\Settings;

/** Previsione di cassa: sotto quale saldo avvisare. */
class PrevisioneCassaSettings extends ImpostazioniAssociazione
{
    public float $soglia;

    public static function group(): string
    {
        return 'previsione_cassa';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return ['soglia' => round(max(0, (float) ($valori['soglia'] ?? 0)), 2)];
    }
}
