<?php

namespace App\Support;

/**
 * Totale di una distinta come lo leggono le persone: se una parte non si è
 * mossa, prima l'importo che conta in banca e poi quello con cui è nata.
 */
final class TotaleDistinta
{
    /**
     * @param  array<string, int>  $esclusi  parola al singolare, con finale in «o» => quanti
     */
    public static function scritto(float|string $totale, float $effettivo, array $esclusi): string
    {
        if (ScorporoIva::inCentesimi($totale) === ScorporoIva::inCentesimi($effettivo)) {
            return self::euro($totale);
        }
        $quanti = [];
        foreach (array_filter($esclusi) as $parola => $n) {
            $quanti[] = $n.' '.($n === 1 ? $parola : substr($parola, 0, -1).'i');
        }

        return self::euro($effettivo).' su '.self::euro($totale).($quanti === [] ? '' : ' ('.implode(', ', $quanti).')');
    }

    private static function euro(float|string $importo): string
    {
        return '€ '.number_format((float) $importo, 2, ',', '.');
    }
}
