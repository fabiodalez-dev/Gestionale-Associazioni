<?php

namespace App\Services\Registro;

use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * Libro soci ufficiale (f.13 del piano vita sociale): snapshot read-only
 * del registro cronologico dei soci ammessi, con numero progressivo di
 * iscrizione PER ANNO (ordinamento per data di ammissione), delibera di
 * ammissione (f.14, dalla richiesta di iscrizione approvata) e data/motivo
 * di cessazione (f.15, dall'ultima cessazione registrata).
 *
 * Esclude le pre-iscrizioni non ancora ammesse (In Attesa / In Attesa di
 * Pagamento): non fanno ancora parte del libro soci. Esclude anche i soli
 * tesserati sportivi (modalità ASD/SSD, issue #83): non sono soci.
 *
 * @phpstan-type RigaLibroSoci array{progressivo: int, anno: int, socio: Socio, delibera_numero: string|null, delibera_data: \Carbon\Carbon|null, cessazione: \App\Models\Cessazione|null}
 */
class LibroSociService
{
    /** Stati esclusi dal libro: non ancora ammessi. */
    public const STATI_ESCLUSI = [
        Socio::STATO_IN_ATTESA,
        Socio::STATO_IN_ATTESA_DI_PAGAMENTO,
        Socio::STATO_NON_AMMESSO,
    ];

    /** Soci letti per blocco dal database nel generatore delle righe. */
    public const BLOCCO_LETTURA = 500;

    /**
     * Righe del libro soci (eventualmente filtrate per anno di ammissione).
     * Il progressivo è calcolato SEMPRE sull'intero anno del registro, così
     * la numerazione resta stabile anche con il filtro attivo.
     *
     * @return list<RigaLibroSoci>
     */
    public function righe(?int $anno = null): array
    {
        return $this->righeLazy($anno)->values()->all();
    }

    /**
     * Generatore delle righe (#58): ordine data di ammissione, creazione, id;
     * il database si legge a blocchi di BLOCCO_LETTURA soci con relazioni e
     * delibere caricate per blocco, così il libro non sta mai tutto in
     * memoria. Il progressivo riparte a ogni anno; con il filtro per anno si
     * leggono solo i soci di quell'anno, e il progressivo non cambia perché
     * dipende solo dalle ammissioni dello stesso anno.
     *
     * @return LazyCollection<int, RigaLibroSoci>
     */
    public function righeLazy(?int $anno = null): LazyCollection
    {
        $query = Socio::query()
            ->sociEffettivi()
            ->whereNotIn('stato', self::STATI_ESCLUSI)
            ->whereNotNull('data_iscrizione')
            ->when($anno !== null, fn ($q) => $this->soloAnno($q, $anno))
            ->with([
                'tipoSocio',
                'cessazioni' => fn ($q) => $q->orderByDesc('data')->orderByDesc('created_at'),
            ])
            ->orderBy('data_iscrizione')
            ->orderBy('created_at')
            ->orderBy((new Socio)->qualifyColumn('id'));

        return LazyCollection::make(function () use ($query) {
            /** @var array<int, int> $contatori */
            $contatori = [];

            foreach ($query->lazy(self::BLOCCO_LETTURA)->chunk(self::BLOCCO_LETTURA) as $blocco) {
                // Delibere di ammissione (f.14): dalla richiesta approvata del socio
                $delibere = RichiestaIscrizione::query()
                    ->where('stato', RichiestaIscrizione::STATO_APPROVATA)
                    ->whereIn('socio_id', $blocco->pluck('id'))
                    ->whereNotNull('delibera_numero')
                    ->orderBy('gestita_at')
                    ->get()
                    ->keyBy('socio_id');

                foreach ($blocco as $socio) {
                    $annoAmmissione = (int) $socio->data_iscrizione->year;
                    $contatori[$annoAmmissione] = (int) ($contatori[$annoAmmissione] ?? 0) + 1;

                    /** @var RichiestaIscrizione|null $richiesta */
                    $richiesta = $delibere->get($socio->id);

                    yield [
                        'progressivo' => $contatori[$annoAmmissione],
                        'anno' => $annoAmmissione,
                        'socio' => $socio,
                        'delibera_numero' => $richiesta?->delibera_numero,
                        'delibera_data' => $richiesta?->delibera_data,
                        'cessazione' => $socio->cessazioni->first(),
                    ];
                }
            }
        });
    }

    /**
     * Iscrizioni per anno (anno => totale), per le intestazioni dei gruppi
     * del PDF a blocchi senza dover caricare tutte le righe.
     *
     * @return array<int, int>
     */
    public function totaliPerAnno(?int $anno = null): array
    {
        $totali = [];

        Socio::query()
            ->sociEffettivi()
            ->whereNotIn('stato', self::STATI_ESCLUSI)
            ->whereNotNull('data_iscrizione')
            ->when($anno !== null, fn ($q) => $this->soloAnno($q, $anno))
            ->select('data_iscrizione')
            ->toBase()
            ->cursor()
            ->each(function ($riga) use (&$totali): void {
                $annoRiga = (int) substr((string) $riga->data_iscrizione, 0, 4);
                $totali[$annoRiga] = ($totali[$annoRiga] ?? 0) + 1;
            });

        ksort($totali);

        return $totali;
    }

    /**
     * Ammissioni dell'anno, con un intervallo semiaperto: vale anche se la
     * data è salvata con l'ora (SQLite) e usa l'indice, a differenza di YEAR().
     *
     * @param  Builder<Socio>  $query
     */
    private function soloAnno($query, int $anno): void
    {
        $query->where('data_iscrizione', '>=', sprintf('%04d-01-01', $anno))
            ->where('data_iscrizione', '<', sprintf('%04d-01-01', $anno + 1));
    }

    /**
     * Anni di ammissione presenti nel registro (decrescenti), per il filtro.
     *
     * @return list<int>
     */
    public function anni(): array
    {
        return Socio::query()
            ->sociEffettivi()
            ->whereNotIn('stato', self::STATI_ESCLUSI)
            ->whereNotNull('data_iscrizione')
            ->get(['data_iscrizione'])
            ->map(fn (Socio $socio): int => (int) $socio->data_iscrizione->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }
}
