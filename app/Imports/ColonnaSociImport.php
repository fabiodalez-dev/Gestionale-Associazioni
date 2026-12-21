<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithReadFilter;
use Maatwebsite\Excel\Concerns\WithStartRow;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Una sola colonna del primo foglio, dalla riga 2: per l'import a blocchi
 * (#57) serve sapere in anticipo quali numeri socio sono scritti nel file,
 * così la numerazione automatica dei primi blocchi non li occupa. Il filtro
 * di lettura tiene in memoria solo quella colonna.
 */
class ColonnaSociImport implements Import, WithMultipleSheets, WithReadFilter, WithStartRow
{
    /**
     * @param  int  $indice  indice della colonna, base 0
     */
    public function __construct(public readonly int $indice) {}

    /**
     * @return array<int, self>
     */
    public function sheets(): array
    {
        return [0 => $this];
    }

    public function startRow(): int
    {
        return 2;
    }

    public function readFilter(): IReadFilter
    {
        return new FiltroRighe(2, null, Coordinate::stringFromColumnIndex($this->indice + 1));
    }
}
