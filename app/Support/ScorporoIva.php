<?php

namespace App\Support;

/**
 * Scorporo dell'IVA da un prezzo comprensivo, in centesimi interi (issue
 * #83): unico calcolo per le ricevute delle quote (NotaFiscaleRicevuta) e
 * per i movimenti di prima nota (IvaMovimento), così lo stesso incasso ha
 * lo stesso imponibile e la stessa imposta in entrambi.
 *
 *   imponibile = lordo / (1 + aliquota / 100), al centesimo (mezzo per eccesso)
 *   imposta    = lordo - imponibile
 *
 * imponibile + imposta è sempre il lordo esatto (100,00 al 22% = 81,97 +
 * 18,03). L'aliquota si legge in centesimi di punto (22% = 2200) per
 * restare negli interi.
 */
final class ScorporoIva
{
    /**
     * @return array{imponibile: int, imposta: int} centesimi
     */
    public static function centesimi(int $lordo, float $aliquota): array
    {
        $base = 10000 + (int) round($aliquota * 100);
        if ($base <= 10000) {
            return ['imponibile' => $lordo, 'imposta' => 0];
        }

        $segno = $lordo < 0 ? -1 : 1;
        $assoluto = abs($lordo);
        $imponibile = $segno * intdiv($assoluto * 10000 * 2 + $base, $base * 2);

        return ['imponibile' => $imponibile, 'imposta' => $lordo - $imponibile];
    }

    /**
     * Scorporo da un importo in euro.
     *
     * @return array{imponibile: float, imposta: float}
     */
    public static function euro(float|string $lordo, float $aliquota): array
    {
        ['imponibile' => $imponibile, 'imposta' => $imposta] = self::centesimi(self::inCentesimi($lordo), $aliquota);

        return ['imponibile' => $imponibile / 100.0, 'imposta' => $imposta / 100.0];
    }

    /**
     * Quota detraibile di un'imposta, al centesimo (mezzo per eccesso).
     */
    public static function detraibile(int $imposta, int $percentuale): int
    {
        $percentuale = max(0, min(100, $percentuale));
        $segno = $imposta < 0 ? -1 : 1;

        return $segno * intdiv(abs($imposta) * $percentuale * 2 + 100, 200);
    }

    public static function inCentesimi(float|string|null $euro): int
    {
        return (int) round((float) $euro * 100);
    }
}
