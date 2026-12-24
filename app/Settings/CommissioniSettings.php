<?php

namespace App\Settings;

/** Commissioni dei pagamenti online: spente all'inizio, partono dagli incassi della data scelta. */
class CommissioniSettings extends ImpostazioniAssociazione
{
    public bool $attive;

    /** Primo giorno di incassi da seguire (Y-m-d). */
    public string $dal;

    public static function group(): string
    {
        return 'commissioni_online';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $dal = is_string($valori['dal'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valori['dal']) === 1 ? $valori['dal'] : '';

        return ['attive' => $dal !== '' && ($valori['attive'] ?? false), 'dal' => $dal];
    }
}
