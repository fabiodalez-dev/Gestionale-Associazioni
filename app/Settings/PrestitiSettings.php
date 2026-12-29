<?php

namespace App\Settings;

/** Prestiti chiesti dai soci nelle loro pagine. */
class PrestitiSettings extends ImpostazioniAssociazione
{
    public bool $attivi;

    /** @var list<string> Categorie dell'inventario che i soci vedono. */
    public array $categorie;

    /** Durata di un prestito e di ogni proroga. */
    public int $giorni;

    /** Quanti prestiti e richieste insieme per socio. */
    public int $massimo;

    /** Proroghe che il socio può fare da solo. */
    public int $proroghe;

    /** Chi è in ritardo non chiede altro. */
    public bool $blocca_ritardo;

    public static function group(): string
    {
        return 'prestiti';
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
            'categorie' => array_values(array_filter((array) ($valori['categorie'] ?? []), fn (mixed $c): bool => is_string($c) && $c !== '')),
            'giorni' => $numero('giorni', 14, 1, 365),
            'massimo' => $numero('massimo', 3, 1, 50),
            'proroghe' => $numero('proroghe', 1, 0, 10),
            'blocca_ritardo' => filter_var($valori['blocca_ritardo'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
