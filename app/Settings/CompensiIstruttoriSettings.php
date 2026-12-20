<?php

namespace App\Settings;

/**
 * Soglie dei compensi degli istruttori (#103): il riepilogo avvisa quando il
 * totale dell'anno di un istruttore si avvicina a una soglia o la supera.
 *
 * I valori predefiniti sono quelli indicati dalla Riforma dello Sport al
 * momento della scrittura; restano modificabili dall'associazione perché la
 * norma può cambiare e il totale considera solo i compensi registrati qui.
 */
class CompensiIstruttoriSettings extends ImpostazioniAssociazione
{
    public const SOGLIA_CONTRIBUTI_DEFAULT = 5000.0;

    public const SOGLIA_FISCALE_DEFAULT = 15000.0;

    public const PERCENTUALE_AVVISO_DEFAULT = 80;

    /** Soglia dei contributi previdenziali, in euro all'anno (0 = nessun avviso). */
    public float $soglia_contributi;

    /** Soglia fiscale, in euro all'anno (0 = nessun avviso). */
    public float $soglia_fiscale;

    /** Percentuale della soglia oltre la quale il riepilogo avvisa che ci si avvicina. */
    public int $percentuale_avviso;

    public static function group(): string
    {
        return 'compensi_istruttori';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    /**
     * Soglie attive, dalla più alta alla più bassa.
     *
     * @return list<array{chiave: string, etichetta: string, importo: float}>
     */
    public function soglie(): array
    {
        $soglie = array_values(array_filter([
            ['chiave' => 'fiscale', 'etichetta' => 'Soglia fiscale', 'importo' => $this->soglia_fiscale],
            ['chiave' => 'contributi', 'etichetta' => 'Soglia contributi', 'importo' => $this->soglia_contributi],
        ], fn (array $s) => $s['importo'] > 0));
        usort($soglie, fn (array $a, array $b) => $b['importo'] <=> $a['importo']);

        return $soglie;
    }

    protected static function normalizza(array $valori): array
    {
        $importo = function (mixed $valore, float $default): float {
            if ($valore === null || $valore === '' || ! is_numeric($valore) || (float) $valore < 0) {
                return $default;
            }

            return round((float) $valore, 2);
        };
        $percentuale = $valori['percentuale_avviso'] ?? null;
        $percentuale = is_numeric($percentuale) ? (int) $percentuale : self::PERCENTUALE_AVVISO_DEFAULT;

        return [
            'soglia_contributi' => $importo($valori['soglia_contributi'] ?? null, self::SOGLIA_CONTRIBUTI_DEFAULT),
            'soglia_fiscale' => $importo($valori['soglia_fiscale'] ?? null, self::SOGLIA_FISCALE_DEFAULT),
            'percentuale_avviso' => $percentuale >= 1 && $percentuale <= 100 ? $percentuale : self::PERCENTUALE_AVVISO_DEFAULT,
        ];
    }
}
