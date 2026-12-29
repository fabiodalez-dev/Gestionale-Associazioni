<?php

namespace App\Settings;

/** Appuntamenti con la segreteria presi dai soci. */
class AppuntamentiSettings extends ImpostazioniAssociazione
{
    public bool $attivi;

    /** Ore di preavviso: più vicino di così non si prenota. */
    public int $preavviso;

    /** Fino a quanti giorni avanti. */
    public int $avanti;

    /** Appuntamenti futuri insieme per socio. */
    public int $massimo;

    /** Dove si va e che cosa portare. */
    public ?string $istruzioni;

    public static function group(): string
    {
        return 'appuntamenti';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $numero = fn (string $chiave, int $base, int $minimo, int $massimo): int => max($minimo, min($massimo, is_numeric($valori[$chiave] ?? null) ? (int) $valori[$chiave] : $base));

        return [
            'attivi' => filter_var($valori['attivi'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'preavviso' => $numero('preavviso', 24, 0, 336),
            'avanti' => $numero('avanti', 30, 1, 60),
            'massimo' => $numero('massimo', 1, 1, 10),
            'istruzioni' => is_string($valori['istruzioni'] ?? null) && trim($valori['istruzioni']) !== '' ? trim($valori['istruzioni']) : null,
        ];
    }
}
