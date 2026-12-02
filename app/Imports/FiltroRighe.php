<?php

namespace App\Imports;

use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Filtro di lettura di PhpSpreadsheet per gli import a blocchi (#57): il
 * lettore carica in memoria solo le celle delle righe da $primaRiga a
 * $ultimaRiga (null = fino in fondo) e, se indicata, di una sola colonna.
 * Le altre celle vengono scartate durante la lettura, quindi la memoria
 * dipende dal blocco e non dalla lunghezza del file.
 */
class FiltroRighe implements IReadFilter
{
    public function __construct(
        private readonly int $primaRiga,
        private readonly ?int $ultimaRiga = null,
        private readonly ?string $colonna = null,
    ) {}

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return $row >= $this->primaRiga
            && ($this->ultimaRiga === null || $row <= $this->ultimaRiga)
            && ($this->colonna === null || $columnAddress === $this->colonna);
    }
}
