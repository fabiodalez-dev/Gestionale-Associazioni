<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithLimit;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Lettura della sola riga di intestazione del primo foglio del file di
 * import soci, per la pagina di mappatura delle colonne.
 */
class IntestazioneSociImport implements Import, WithLimit, WithMultipleSheets
{
    /**
     * @return array<int, self>
     */
    public function sheets(): array
    {
        return [0 => $this];
    }

    public function limit(): int
    {
        return 1;
    }
}
