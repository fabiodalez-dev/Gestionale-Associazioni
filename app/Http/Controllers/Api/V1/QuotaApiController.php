<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\ApiV1\QuotaData;
use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Services\ApiV1\ApiClientContext;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Pagamenti\RicevutaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * REST API v1 — quote (sola lettura, permesso quote:read).
 */
class QuotaApiController extends Controller
{
    use ApiV1Responses;
    use FileApi;

    /** Stati filtro ammessi (parità legacy). */
    private const STATI = [Quota::STATO_PAGATA, Quota::STATO_DA_PAGARE, Quota::STATO_SCADUTA, Quota::STATO_IN_SCADENZA];

    /**
     * GET /api/v1/quote/{socio_id} — tutte le quote di un socio (senza paginazione).
     */
    public function perSocio(Request $request, string $socioId): JsonResponse
    {
        $client = $this->apiClient($request);

        if (! $this->isUuidLike($socioId)) {
            return $this->apiError(400, 'invalid_id', 'ID socio non valido.');
        }

        /** @var Socio|null $socio */
        $socio = Socio::allTenants()
            ->where('id', $socioId)
            ->when(! $client->isGlobale(), fn (Builder $q) => $q->where('associazione_id', $client->associazioneId))
            ->first();

        if (! $socio) {
            return $this->apiError(404, 'socio_not_found', 'Socio non trovato.');
        }

        // Le quote sono filtrate per socio + associazione DEL SOCIO
        // (corretto anche per i client globali).
        $quote = Quota::allTenants()
            ->where('socio_id', $socio->id)
            ->where('associazione_id', $socio->associazione_id)
            ->orderByDesc('anno')
            ->get();

        $socioPayload = [
            'id' => $socio->id,
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'numero_socio' => $socio->numero_socio,
        ];

        if ($client->isGlobale()) {
            $socioPayload['associazione_id'] = $socio->associazione_id;
        }

        return response()->json([
            'success' => true,
            'socio' => $socioPayload,
            'quote' => $quote->map(fn (Quota $q) => QuotaData::fromQuota($q))->values(),
        ]);
    }

    /** GET /api/v1/quote/dettaglio/{id} — una sola quota, per esempio quella di un webhook. */
    public function dettaglio(Request $request, string $id): JsonResponse
    {
        $client = $this->apiClient($request);
        $quota = $this->quota($client, $id)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('associazione'), 'associazione:id,nome'])->first();
        if ($quota === null) {
            return $this->apiError(404, 'not_found', 'Quota non trovata.');
        }

        return response()->json(['success' => true, 'quota' => QuotaData::fromQuota($quota, conSocio: true, globale: $client->isGlobale())->toArray() + [
            'socio_id' => $quota->socio_id,
            'metodo_pagamento' => $quota->metodo_pagamento,
        ]]);
    }

    /**
     * GET /api/v1/quote/dettaglio/{id}/ricevuta.pdf — solo una ricevuta già
     * emessa: emetterla da qui consumerebbe un numero e, se si arriva prima
     * del pagamento appena registrato, il socio non riceverebbe l'email.
     */
    public function ricevuta(Request $request, RicevutaService $ricevute, NotaFiscaleRicevuta $fisco, string $id): JsonResponse|Response
    {
        $quota = $this->quota($this->apiClient($request), $id)->first();
        if ($quota === null) {
            return $this->apiError(404, 'not_found', 'Quota non trovata.');
        }
        if (! $quota->isPagata()) {
            return $this->apiError(409, 'quota_not_paid', 'La quota non è pagata.');
        }
        $ricevuta = Ricevuta::allTenants()->where('quota_id', $quota->id)->first();
        if ($ricevuta === null) {
            return $this->apiError(409, 'receipt_not_issued', 'La ricevuta non è ancora stata emessa: riprova tra qualche secondo.');
        }
        // I testi per la segreteria contengono il nome di chi ha pagato: qui solo i codici
        $mancanti = array_keys($fisco->completaDetrazione($ricevuta));
        if ($mancanti !== [] && ! $request->boolean('senza_detrazione')) {
            return response()->json([
                'success' => false,
                'error' => 'Alla ricevuta manca un dato per la nota sulla detrazione. Con senza_detrazione=1 si scarica senza la nota.',
                'code' => 'missing_fiscal_data',
                'mancanti' => $mancanti,
            ], 409);
        }
        $this->registraScarico($request, $ricevuta, 'Ricevuta scaricata');

        return response($ricevute->pdfContent($ricevuta), 200, $this->intestazioniFile('application/pdf')
            + ['Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"']);
    }

    /** @return Builder<Quota> */
    private function quota(ApiClientContext $client, string $id): Builder
    {
        return Quota::allTenants()->whereKey($id)
            ->when(! $client->isGlobale(), fn (Builder $q) => $q->where('quote.associazione_id', $client->associazioneId));
    }

    /**
     * GET /api/v1/quote — lista paginata con dati socio.
     *
     * Filtri legacy: anno, stato (whitelist). In aggiunta (miglioramento 24):
     * filter[anno], filter[stato], filter[tipo], filter[categoria] e sort
     * (anno, importo, data_scadenza).
     */
    public function index(Request $request): JsonResponse
    {
        $client = $this->apiClient($request);
        ['page' => $page, 'limit' => $limit] = $this->paginazione($request);

        $filtroAssoc = $client->filtroAssociazione($request->query('associazione_id'));

        try {
            $query = QueryBuilder::for(
                Quota::allTenants()
                    ->when($filtroAssoc, fn (Builder $q) => $q->where('quote.associazione_id', $filtroAssoc)),
                $request
            )
                ->allowedFilters(...[
                    AllowedFilter::exact('anno'),
                    AllowedFilter::callback('stato', fn (Builder $q, mixed $valore) => $this->filtraStato($q, $valore)),
                    AllowedFilter::partial('tipo'),
                    // Modalità ASD/SSD: associativa, corso, carnet, centro_estivo
                    AllowedFilter::exact('categoria'),
                ])
                ->allowedSorts(...[
                    AllowedSort::field('anno'),
                    AllowedSort::field('importo'),
                    AllowedSort::field('data_scadenza'),
                ])
                ->getEloquentBuilder();
        } catch (InvalidFilterQuery|InvalidSortQuery $e) {
            return $this->apiError(400, 'invalid_filter', $e->getMessage());
        }

        if (is_numeric($request->query('anno'))) {
            $query->where('anno', (int) $request->query('anno'));
        }

        $stato = $request->query('stato');
        if (is_string($stato) && in_array($stato, self::STATI, true)) {
            $this->filtraStato($query, $stato);
        }

        $total = (clone $query)->count();

        $quote = $query
            ->with(array_filter([
                'socio' => fn ($q) => $q->withoutGlobalScope('associazione'),
                $client->isGlobale() ? 'associazione:id,nome' : null,
            ]))
            ->when(
                ! $request->filled('sort'),
                fn (Builder $q) => $q
                    ->orderByDesc('anno')
                    ->orderBy(
                        Socio::withoutGlobalScopes()->select('cognome')->whereColumn('soci.id', 'quote.socio_id')
                    )
                    ->orderBy(
                        Socio::withoutGlobalScopes()->select('nome')->whereColumn('soci.id', 'quote.socio_id')
                    )
            )
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'success' => true,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'quote' => $quote
                ->map(fn (Quota $q) => QuotaData::fromQuota($q, conSocio: true, globale: $client->isGlobale()))
                ->values(),
        ]);
    }

    /**
     * Le risposte distinguono solo Pagata e Da Pagare, quindi il filtro
     * "Da Pagare" comprende le quote scadute e in scadenza.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function filtraStato(Builder $query, mixed $valori): void
    {
        $stati = array_intersect(array_map(strval(...), (array) $valori), self::STATI);

        // Solo valori sconosciuti: nessun risultato, come un filtro esatto
        if ($stati === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $q) use ($stati): void {
            foreach ($stati as $stato) {
                $q->orWhere(fn (Builder $uno) => $stato === Quota::STATO_DA_PAGARE ? $uno->whereNull('data_pagamento') : $uno->scopes(['conStato' => [$stato]]));
            }
        });
    }
}
