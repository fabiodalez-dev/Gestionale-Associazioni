<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithLimit;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Lettura della sola riga di intestazione del primo foglio del file di
 * import soci, per la pagina di mappatura delle colonne. Il filtro di
 * lettura evita di caricare in memoria tutto il file (#57).
 */
class IntestazioneSociImport implements Import, WithLimit, WithMultipleSheets, WithReadFilter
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

    public function readFilter(): IReadFilter
    {
        return new FiltroRighe(1, 1);
    }
}
