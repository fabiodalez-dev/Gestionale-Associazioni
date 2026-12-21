<?php

namespace App\Imports;

use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Filtro di lettura di PhpSpreadsheet per gli import a blocchi (#57): il
 * lettore carica in memoria solo le celle delle righe da $primaRiga a
 * $ultimaRiga (null = fino in fondo) e, se indicata, di una sola colonna.
 * Le altre celle vengono scartate durante la lettura, quindi la memoria
 * dipende dal blocco e non dalla lunghezza del file.
 *
 * Il lettore chiede al filtro di ogni cella con un valore, anche di quelle
 * che poi scarta: così il filtro sa se dopo $ultimaRiga il primo foglio ha
 * ancora celle piene (contenutoOltre()). Le righe vuote non arrivano al
 * filtro (il lettore CSV non crea celle per i valori vuoti), quindi l'ultima
 * riga caricata non basta a dire se il file è finito: un blocco che finisce
 * con righe vuote sembrerebbe l'ultimo.
 */
class FiltroRighe implements IReadFilter
{
    /** Nome del primo foglio letto: le celle degli altri fogli non contano. */
    private ?string $foglio = null;

    private bool $contenutoOltre = false;

    public function __construct(
        private readonly int $primaRiga,
        private readonly ?int $ultimaRiga = null,
        private readonly ?string $colonna = null,
    ) {}

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        $this->foglio ??= $worksheetName;

        if ($this->ultimaRiga !== null && $row > $this->ultimaRiga) {
            if ($worksheetName === $this->foglio) {
                $this->contenutoOltre = true;
            }

            return false;
        }

        return $row >= $this->primaRiga
            && ($this->colonna === null || $columnAddress === $this->colonna);
    }

    /**
     * Nel primo foglio c'è almeno una cella piena dopo $ultimaRiga?
     */
    public function contenutoOltre(): bool
    {
        return $this->contenutoOltre;
    }
}
