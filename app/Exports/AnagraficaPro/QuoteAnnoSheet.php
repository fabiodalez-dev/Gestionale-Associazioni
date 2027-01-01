<?php

namespace App\Exports\AnagraficaPro;

use App\Models\Associazione;
use App\Models\Quota;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Foglio "Quote {anno}" dell'export multi-foglio (f.25).
 */
class QuoteAnnoSheet implements FromQuery, ShouldAutoSize, WithHeadings, WithMapping, WithTitle
{
    public function __construct(
        private readonly Associazione $associazione,
        private readonly int $anno,
    ) {}

    public function title(): string
    {
        // Excel non accetta la barra nel nome del foglio
        return 'Quote '.str_replace('/', '-', AnnoSociale::per($this->associazione)->scritto($this->anno));
    }

    public function query(): Builder
    {
        return Quota::allTenants()->senzaCestinati()
            ->where('associazione_id', $this->associazione->id)
            ->where('anno', $this->anno)
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderBy('created_at');
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Anno', 'Numero Socio', 'Cognome', 'Nome', 'Importo',
            'Stato', 'Data Pagamento', 'Metodo Pagamento', 'Note',
        ];
    }

    /**
     * @param  Quota  $quota
     * @return list<mixed>
     */
    public function map(mixed $quota): array
    {
        return [
            $quota->annoScritto(),
            $quota->socio?->numero_socio,
            $quota->socio?->cognome,
            $quota->socio?->nome,
            (float) $quota->importo,
            $quota->statoCalcolato(),
            $quota->data_pagamento?->format('d/m/Y'),
            $quota->metodo_pagamento,
            $quota->note,
        ];
    }
}
