<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Iscrizioni\AnnoProssimo;
use App\Services\Quote\CalcoloQuota;
use App\Services\Quote\TermineQuota;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Apertura dell'anno sociale (f.5 del piano Vita sociale): generazione
 * in bulk delle quote del nuovo anno per i soci Attivi del tenant.
 *
 * Idempotente: i soci che hanno già una quota per l'anno vengono saltati.
 * Importo per socio: costo tessera del tipo socio con fallback sul costo
 * tessera dell'associazione (0 se non configurato).
 */
class AperturaAnnoService
{
    public const TIPO_QUOTA = 'Quota Associativa';

    public function __construct(private readonly CalcoloQuota $calcolo, private readonly TermineQuota $termine) {}

    /**
     * Anteprima dell'apertura: numeri e importi senza scrivere nulla.
     *
     * @return array{
     *     soci_attivi: int,
     *     gia_aperte: int,
     *     anno_dopo: int,
     *     da_generare: int,
     *     importo_totale: float,
     *     per_tipo: list<array{tipo: string, soci: int, importo_unitario: float, ridotte: int, importo_totale: float}>
     * }
     */
    public function anteprima(Associazione $associazione, int $anno): array
    {
        $sociAttivi = $this->querySociAttivi($associazione)->count();
        $annoDopo = AnnoProssimo::soloDopo($this->querySociAttivi($associazione), $anno)->count();

        $daGenerare = $this->querySociDaAprire($associazione, $anno)->with('tipoSocio')->get();

        // Stesso calcolo di apri(): l'anteprima è quello che si creerà
        $importi = $daGenerare->mapWithKeys(fn (Socio $s) => [$s->id => $this->calcolo->attributi($s, $this->importoPerSocio($s, $associazione), $anno)]);

        $perTipo = $daGenerare
            ->groupBy(fn (Socio $s) => $s->tipoSocio->nome ?? 'Senza tipo')
            ->map(function ($soci, string $tipo) use ($associazione, $importi) {
                /** @var Socio $primo */
                $primo = $soci->first();
                $unitario = $this->importoPerSocio($primo, $associazione);

                return [
                    'tipo' => $tipo,
                    'soci' => $soci->count(),
                    'importo_unitario' => $unitario,
                    'ridotte' => $soci->filter(fn (Socio $s) => $importi[$s->id]['riduzione_id'] !== null)->count(),
                    'importo_totale' => round($soci->sum(fn (Socio $s) => $importi[$s->id]['importo']), 2),
                ];
            })
            ->sortBy('tipo')
            ->values()
            ->all();

        return [
            'soci_attivi' => $sociAttivi,
            'gia_aperte' => $sociAttivi - $daGenerare->count() - $annoDopo,
            // Ammessi a fine anno direttamente per l'anno dopo: qui non si genera niente (#286)
            'anno_dopo' => $annoDopo,
            'da_generare' => $daGenerare->count(),
            'importo_totale' => round($importi->sum('importo'), 2),
            'per_tipo' => $perTipo,
        ];
    }

    /**
     * Genera in bulk le quote dell'anno per i soci attivi senza quota.
     * Restituisce il numero di quote create. La scadenza scritta a mano vale
     * per tutte così com'è; senza, quella dei rinnovi o la fine dell'anno.
     */
    public function apri(Associazione $associazione, int $anno, ?string $scritta = null): int
    {
        return DB::transaction(function () use ($associazione, $anno, $scritta): int {
            $create = 0;
            $calendario = app(CalendarioAperture::class);
            // Fine dell'anno sociale: 31/12, o fine della stagione sportiva per
            // le ASD (issue #83). Se chiuso per la sede del socio slitta al
            // primo giorno aperto (#35)
            $fineAnno = AnnoSociale::per($associazione)->fine($anno);
            $scadenze = [];

            $this->querySociDaAprire($associazione, $anno)
                ->with('tipoSocio')
                ->chunkById(200, function ($soci) use ($associazione, $anno, $scritta, $calendario, $fineAnno, &$scadenze, &$create): void {
                    foreach ($soci as $socio) {
                        $scadenza = $scritta ?? $scadenze[$socio->sede_id ?? ''] ??= $this->termine->rinnovo($associazione, $anno, $socio->sede_id) ?? $calendario
                            ->slittaSeChiuso($fineAnno, $socio->sede_id, $associazione->id)
                            ->toDateString();

                        Quota::create([
                            'associazione_id' => $associazione->id,
                            'socio_id' => $socio->id,
                            'anno' => $anno,
                            ...$this->calcolo->attributi($socio, $this->importoPerSocio($socio, $associazione), $anno),
                            'data_scadenza' => $scadenza,
                            'data_pagamento' => null,
                            'stato' => Quota::STATO_DA_PAGARE,
                            'tipo' => self::TIPO_QUOTA,
                        ]);
                        $create++;
                    }
                });

            return $create;
        });
    }

    /** Importo pieno, prima delle riduzioni. */
    public function importoPerSocio(Socio $socio, Associazione $associazione): float
    {
        return (float) ($socio->tipoSocio->costo_tessera ?? $associazione->costo_tessera ?? 0);
    }

    /**
     * @return Builder<Socio>
     */
    private function querySociAttivi(Associazione $associazione)
    {
        return Socio::query()
            ->forAssociazione($associazione->id)
            ->where('stato', Socio::STATO_ATTIVO);
    }

    /**
     * Soci attivi SENZA quota sociale per l'anno (qualunque stato della
     * quota): una quota di corso o carnet (modalità ASD) non conta.
     *
     * @return Builder<Socio>
     */
    private function querySociDaAprire(Associazione $associazione, int $anno)
    {
        return AnnoProssimo::escludi($this->querySociAttivi($associazione), $anno)
            // Conta anche una quota annullata: chi l'ha tolta non la vuole riavere
            ->whereNotExists(function ($q) use ($associazione, $anno) {
                $q->selectRaw('1')
                    ->from('quote')
                    ->whereColumn('quote.socio_id', 'soci.id')
                    ->where('quote.associazione_id', $associazione->id)
                    ->where('quote.anno', $anno)
                    ->where('quote.categoria', Quota::CATEGORIA_ASSOCIATIVA);
            });
    }
}
