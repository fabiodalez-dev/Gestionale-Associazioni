<?php

namespace App\Exports\Operativita;

use App\Exports\SociExport;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Soci\SociFilter;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Export della selezione di soci dalle azioni in blocco (f.2 del piano
 * "Gestione 2"). Riusa intestazioni e mappatura di SociExport (stesse
 * colonne dell'export completo), limitando la query agli id selezionati
 * (tenant-scoped dal global scope di Socio). Con la modalità ASD accesa ha
 * anche le colonne dei tesseramenti sportivi, di tutte le stagioni.
 */
class SociSelezioneExport implements FromQuery, ShouldAutoSize, WithHeadings, WithMapping
{
    private readonly SociExport $base;

    private readonly SociFilter $filtro;

    /**
     * @param  list<string>  $sociIds
     */
    public function __construct(private readonly array $sociIds, ?Associazione $associazione = null, ?string $ordine = null)
    {
        $this->filtro = new SociFilter(array_filter(['ordina' => $ordine]), $associazione);
        $this->base = new SociExport($this->filtro);
    }

    /**
     * @return Builder<Socio>
     */
    public function query(): Builder
    {
        $query = SociExport::conTesseramenti(Socio::query(), $this->filtro)
            ->with(['tipoSocio', 'categoriaSocio', 'sede', 'tags', 'ultimaTessera', 'nucleo'])
            ->whereIn('id', $this->sociIds);
        $this->filtro->ordina($query);

        return $query;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->base->headings();
    }

    /**
     * @param  Socio  $socio
     * @return list<mixed>
     */
    public function map(mixed $socio): array
    {
        return $this->base->map($socio);
    }
}
