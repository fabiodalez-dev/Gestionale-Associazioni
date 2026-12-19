<?php

namespace App\Services\Economia;

use App\Models\CategoriaMovimento;
use App\Models\Movimento;

/**
 * Dati fiscali dei movimenti di prima nota (#114): unico punto in cui si
 * scorpora l'IVA. Lo chiama l'evento saving di Movimento, quindi vale per la
 * prima nota, i movimenti automatici di quote, prenotazioni e donazioni e
 * qualsiasi altra creazione via Eloquent.
 *
 * L'importo del movimento resta il lordo. Per una categoria commerciale si
 * calcola in centesimi interi:
 *   imponibile = arrotondamento di lordo / (1 + aliquota / 100)
 *   iva        = lordo - imponibile
 * così imponibile + iva è sempre il lordo esatto (100,00 al 22% = 81,97 +
 * 18,03). Con un codice di esenzione l'aliquota è 0 e l'IVA zero. Per le
 * uscite si registra anche l'IVA detraibile secondo la percentuale della
 * categoria.
 *
 * I valori sono un'istantanea: si ricalcolano solo quando cambiano importo,
 * categoria o tipo del movimento, mai quando cambia la categoria.
 */
class DatiFiscaliMovimento
{
    public function applica(Movimento $movimento): void
    {
        if ($movimento->exists && ! $movimento->isDirty(['importo', 'categoria_id', 'tipo'])) {
            return;
        }

        $categoria = $movimento->categoria_id !== null
            ? CategoriaMovimento::allTenants()->find($movimento->categoria_id)
            : null;

        if ($categoria === null || ! $categoria->isCommerciale()) {
            $movimento->forceFill([
                'natura' => CategoriaMovimento::NATURA_ISTITUZIONALE,
                'aliquota_iva' => null,
                'natura_iva' => null,
                'imponibile' => null,
                'iva' => null,
                'iva_detraibile' => null,
            ]);

            return;
        }

        $naturaIva = $categoria->natura_iva !== null && $categoria->natura_iva !== '' ? $categoria->natura_iva : null;
        $aliquota = $naturaIva !== null ? 0.0 : (float) $categoria->aliquota_iva;

        ['imponibile' => $imponibile, 'iva' => $iva] = self::scorpora((string) $movimento->importo, $aliquota);

        $ivaDetraibile = null;
        if ($movimento->tipo === Movimento::TIPO_USCITA) {
            $percentuale = max(0, min(100, (int) $categoria->detraibilita_iva));
            $ivaDetraibile = self::centesimiInEuro(intdiv(self::euroInCentesimi($iva) * $percentuale * 2 + 100, 200));
        }

        $movimento->forceFill([
            'natura' => CategoriaMovimento::NATURA_COMMERCIALE,
            'aliquota_iva' => number_format($aliquota, 2, '.', ''),
            'natura_iva' => $naturaIva,
            'imponibile' => $imponibile,
            'iva' => $iva,
            'iva_detraibile' => $ivaDetraibile,
        ]);
    }

    /**
     * Scorporo dell'IVA da un importo lordo, arrotondato al centesimo
     * (mezzo centesimo per eccesso). imponibile + iva = lordo esatto.
     *
     * @return array{imponibile: string, iva: string}
     */
    public static function scorpora(string|float $lordo, float $aliquota): array
    {
        $centesimi = self::euroInCentesimi($lordo);

        // Aliquota in centesimi di punto (22% = 2200) per restare negli interi
        $base = 10000 + (int) round($aliquota * 100);
        $imponibile = intdiv($centesimi * 10000 * 2 + $base, $base * 2);

        return [
            'imponibile' => self::centesimiInEuro($imponibile),
            'iva' => self::centesimiInEuro($centesimi - $imponibile),
        ];
    }

    private static function euroInCentesimi(string|float $euro): int
    {
        return (int) round((float) $euro * 100);
    }

    private static function centesimiInEuro(int $centesimi): string
    {
        return number_format($centesimi / 100, 2, '.', '');
    }
}
