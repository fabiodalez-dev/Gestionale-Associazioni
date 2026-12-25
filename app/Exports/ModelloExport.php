<?php

namespace App\Exports;

use Closure;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * Foglio Excel di un modello di esportazione. Tutto ciò che è testo resta
 * testo: Excel non deve togliere gli zeri a CAP e tessere né cambiare le date.
 */
class ModelloExport extends DefaultValueBinder implements FromGenerator, WithCustomValueBinder, WithStrictNullComparison
{
    /** @param  Closure(): Generator<int, array<int, mixed>>  $righe */
    public function __construct(private readonly Closure $righe) {}

    public function generator(): Generator
    {
        yield from ($this->righe)();
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
