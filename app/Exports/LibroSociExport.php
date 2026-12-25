<?php

namespace App\Exports;

use App\Services\Registro\CampiLibroSoci;
use App\Services\Registro\LibroSociService;
use Closure;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

/**
 * Export Excel del libro soci ufficiale (f.13): le righe arrivano già
 * numerate e arricchite (delibera, cessazione) da LibroSociService.
 * Le colonne seguono i campi scelti (#207).
 *
 * @phpstan-import-type RigaLibroSoci from LibroSociService
 */
class LibroSociExport implements FromArray, ShouldAutoSize, WithEvents, WithHeadings, WithMapping
{
    private readonly CampiLibroSoci $campi;

    /**
     * @param  list<RigaLibroSoci>  $righe
     */
    public function __construct(private readonly array $righe, ?CampiLibroSoci $campi = null)
    {
        $this->campi = $campi ?? CampiLibroSoci::tutti();
    }

    /**
     * @return list<RigaLibroSoci>
     */
    public function array(): array
    {
        return $this->righe;
    }

    /**
     * @return list<string>|list<list<string>>
     */
    public function headings(): array
    {
        $intestazioni = array_keys($this->colonne());

        return $this->campi->estratto()
            ? [[trim($this->campi->titolo().'. '.$this->campi->avvisoCessati())], $intestazioni]
            : $intestazioni;
    }

    /**
     * @param  RigaLibroSoci  $riga
     * @return list<mixed>
     */
    public function map(mixed $riga): array
    {
        return array_values(array_map(fn (Closure $valore): mixed => $valore($riga), $this->colonne()));
    }

    /**
     * La dicitura «Estratto» sta su tutta la riga, e va a capo: così non
     * allarga la prima colonna e con poche colonne non esce tagliata.
     *
     * @return array<class-string, Closure>
     */
    public function registerEvents(): array
    {
        return $this->campi->estratto()
            ? [AfterSheet::class => function (AfterSheet $evento): void {
                $foglio = $evento->sheet->getDelegate();
                $foglio->mergeCells('A1:'.Coordinate::stringFromColumnIndex(count($this->colonne())).'1');
                $foglio->getStyle('A1')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
                // Le celle unite non si allungano da sole
                $foglio->getRowDimension(1)->setRowHeight(32);
            }]
            : [];
    }

    /**
     * Intestazione => valore, con i soli campi scelti.
     *
     * @return array<string, Closure(RigaLibroSoci): mixed>
     */
    private function colonne(): array
    {
        $se = fn (string $campo, array $colonne): array => $this->campi->ha($campo) ? $colonne : [];

        return [
            'N. progressivo' => fn (array $r) => $r['progressivo'],
            'Anno' => fn (array $r) => $r['anno'],
            ...$se('numero_socio', ['Numero Socio' => fn (array $r) => $r['socio']->numero_socio]),
            'Cognome' => fn (array $r) => $r['socio']->cognome,
            'Nome' => fn (array $r) => $r['socio']->nome,
            ...$se('codice_fiscale', ['Codice Fiscale' => fn (array $r) => $r['socio']->codice_fiscale]),
            ...$se('data_nascita', ['Data di Nascita' => fn (array $r) => $r['socio']->data_nascita?->format('d/m/Y')]),
            ...$se('indirizzo', ['Indirizzo' => fn (array $r) => trim(($r['socio']->indirizzo ?? '').' '.($r['socio']->cap ?? '').' '.($r['socio']->citta ?? '').' '.($r['socio']->provincia ?? ''))]),
            ...$se('tipo_socio', ['Tipo Socio' => fn (array $r) => $r['socio']->tipoSocio?->nome]),
            // mai null: il libro include solo soci con data di ammissione
            'Data Ammissione' => fn (array $r) => $r['socio']->data_iscrizione->format('d/m/Y'),
            ...$se('delibera', [
                'Delibera N.' => fn (array $r) => $r['delibera_numero'],
                'Delibera Data' => fn (array $r) => $r['delibera_data']?->format('d/m/Y'),
            ]),
            ...$se('stato', ['Stato' => fn (array $r) => $r['socio']->stato]),
            ...$se('cessazione', [
                'Data Cessazione' => fn (array $r) => $r['cessazione']?->data?->format('d/m/Y'),
                'Tipo Cessazione' => fn (array $r) => $r['cessazione']?->tipo,
            ]),
            ...$se('motivo_cessazione', ['Motivo Cessazione' => fn (array $r) => $r['cessazione']?->motivo]),
        ];
    }
}
