<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\ApiV1\QuotaData;
use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Http\Requests\Quote\RegistraPagamentoRequest;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\ApiV1\ApiClientContext;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Pagamenti\BonificoQuota;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Quote\TermineQuota;
use App\Support\ModalitaAsdAttiva;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * REST API v1 — quote: lettura (quote:read), creazione (quote:write) e
 * pagamenti (quote.pagamenti:write, #374).
 */
class QuotaApiController extends Controller
{
    use ApiV1Responses;
    use CorpoJson;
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
            ->withExists($this->conRicevuta())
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
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('associazione')->withTrashed(), 'associazione:id,nome'])->withExists($this->conRicevuta())->first();
        if ($quota === null) {
            return $this->apiError(404, 'not_found', 'Quota non trovata.');
        }
        if (! $quota->isPagata()) {
            $quota->codicePagamento();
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

    /**
     * POST /api/v1/quote — una quota da pagare. L'importo è quello scritto:
     * le riduzioni automatiche non si applicano. Con non_duplicare, se il
     * socio ne ha già una dello stesso anno e tipo, anche annullata, risponde
     * con quella.
     */
    public function store(Request $request): JsonResponse
    {
        $corpo = $this->pulisci($this->corpoJson($request));
        $associazione = $this->associazioneScelta($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        $dati = $this->valida($corpo, [
            // Con la sede di chi possiede il token: resta lo scope del modello
            'socio_id' => ['bail', 'required', 'uuid', function (string $campo, mixed $id, Closure $fail) use ($associazione): void {
                $socio = Socio::allTenants()->where('associazione_id', $associazione->id)->find($id);
                if ($socio === null) {
                    $fail('non trovato in questa associazione.');
                } elseif ($socio->stato === Socio::STATO_NON_AMMESSO) {
                    $fail(Quota::MESSAGGIO_NON_AMMESSO);
                }
            }],
            'anno' => ['required', 'integer', 'between:2000,2100'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'data_scadenza' => ['nullable', 'string', 'date_format:Y-m-d'],
            'tipo' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'non_duplicare' => ['sometimes', 'required', 'boolean'],
        ]);
        $chiave = ['associazione_id' => $associazione->id, 'socio_id' => $dati['socio_id'], 'anno' => (int) $dati['anno'], 'tipo' => $dati['tipo'] ?? 'Quota Associativa'];

        $quota = DB::transaction(function () use ($chiave, $dati, $associazione): Quota {
            // Due invii insieme: il secondo aspetta e trova la prima
            $socio = Socio::allTenants()->lockForUpdate()->findOrFail($dati['socio_id']);
            // La domanda può essere stata respinta un momento fa
            $this->valida(['socio_id' => $socio->stato], ['socio_id' => [Rule::notIn([Socio::STATO_NON_AMMESSO])]], ['socio_id.not_in' => Quota::MESSAGGIO_NON_AMMESSO]);
            // Anche una quota annullata: chi l'ha tolta non la vuole riavere dalla sincronizzazione di stanotte
            $gia = ($dati['non_duplicare'] ?? false)
                ? Quota::allTenants()->conAnnullate()->where($chiave)->orderByRaw('annullata_at is not null')->oldest()->first() : null;

            return $gia ?? Quota::create($chiave + [
                'importo' => $dati['importo'],
                'data_scadenza' => $dati['data_scadenza']
                    ?? PaymentService::scadenzaQuota($socio, $chiave['anno'], app(TermineQuota::class)->rinnovo($associazione, $chiave['anno'], $socio->sede_id)),
                'stato' => Quota::STATO_DA_PAGARE,
                'note' => $dati['note'] ?? null,
            ]);
        });

        return response()->json(['success' => true, 'quota' => $this->esito($quota)], $quota->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * POST /api/v1/quote/dettaglio/{id}/paga — un pagamento già ricevuto, con
     * tutto ciò che ne segue: prima nota, ricevuta, tessera ed email al socio.
     * L'importo serve a non saldare una quota con un bonifico parziale.
     */
    public function paga(Request $request, PaymentService $pagamenti, string $id): JsonResponse
    {
        $quota = $this->quota($this->apiClient($request), $id)->first();
        if ($quota === null) {
            return $this->apiError(404, 'not_found', 'Quota non trovata.');
        }
        $corpo = $this->pulisci($this->corpoJson($request));
        if (is_string($corpo['pagante_codice_fiscale'] ?? null)) {
            $corpo['pagante_codice_fiscale'] = strtoupper($corpo['pagante_codice_fiscale']);
        }
        $dati = $this->valida($corpo, [
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'metodo' => ['required', 'string', Rule::in(RegistraPagamentoRequest::METODI_OFFLINE)],
            'data_pagamento' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::adesso()->toDateString()],
            'pagante_nome' => ['nullable', 'string', 'max:200', 'required_with:pagante_codice_fiscale'],
            'pagante_codice_fiscale' => ['bail', 'nullable', 'string', 'max:16', 'codice_fiscale'],
        ]);
        $utente = $request->attributes->get('api_utente');
        $pagante = isset($dati['pagante_nome']) ? ['nome' => $dati['pagante_nome'], 'codice_fiscale' => $dati['pagante_codice_fiscale'] ?? null] : null;

        // Letto prima della transazione e tenuto in memoria: dentro, una lettura normale prima
        // del contatore delle tessere fisserebbe la vista dei dati troppo presto (MariaDB 11.6)
        ModalitaAsdAttiva::annoSociale($quota->associazione_id);

        return DB::transaction(function () use ($quota, $pagamenti, $dati, $utente, $pagante): JsonResponse {
            // Riletta sotto blocco: importo e distinte SEPA possono cambiare fino all'ultimo
            $quota = Quota::allTenants()->lockForUpdate()->findOrFail($quota->id);
            $errore = match (true) {
                $quota->isPagata() => ['quota_already_paid', 'La quota è già pagata.'],
                // Bloccante: una lettura normale fisserebbe la vista dei dati prima del contatore delle tessere
                CalcoloQuota::addebitoInCorso($quota, true) => ['sepa_in_progress', 'La quota è in un addebito SEPA di cui non si sa ancora l\'esito.'],
                abs((float) $quota->importo - (float) $dati['importo']) >= 0.005 => ['amount_mismatch', 'L\'importo non è quello della quota: il pagamento va controllato a mano.'],
                default => null,
            };
            if ($errore !== null) {
                return response()->json(['success' => false, 'error' => $errore[1], 'code' => $errore[0], 'quota' => $this->esito($quota)], 409);
            }
            $attivato = $pagamenti->registraIncassoAutomatico($quota, $dati['metodo'], $dati['data_pagamento'], $utente instanceof Utente ? $utente : null, $pagante);

            return response()->json(['success' => true, 'socio_attivato' => $attivato, 'quota' => $this->esito($quota->refresh())]);
        }, 3);
    }

    /**
     * POST /api/v1/quote/dettaglio/{id}/link-pagamento — la pagina pubblica dove
     * pagare. Il link che vale ancora resta quello: rifarlo spegnerebbe quello
     * già mandato al socio.
     */
    public function linkPagamento(Request $request, PaymentService $pagamenti, BonificoQuota $bonifico, string $id): JsonResponse
    {
        $quota = $this->quota($this->apiClient($request), $id)->first();
        if ($quota === null) {
            return $this->apiError(404, 'not_found', 'Quota non trovata.');
        }

        return DB::transaction(function () use ($quota, $pagamenti, $bonifico): JsonResponse {
            $quota = Quota::allTenants()->lockForUpdate()->findOrFail($quota->id);
            if ($quota->isPagata()) {
                return $this->apiError(409, 'quota_already_paid', 'La quota è già pagata.');
            }
            $coordinate = $bonifico->coordinate($quota);
            if ($coordinate === null && PaymentGatewaySetting::forTenant($quota->associazione_id)?->hasOperationalGateway() !== true) {
                return $this->apiError(409, 'payments_not_configured', 'L\'associazione non ha attivato né i pagamenti online né il bonifico.');
            }
            if (! $quota->hasValidPaymentToken()) {
                $pagamenti->generatePaymentToken($quota);
            }

            return response()->json(['success' => true, 'link' => [
                'url' => $pagamenti->paymentUrl($quota),
                'scade_il' => $quota->payment_token_expires?->toIso8601String(),
                'codice_pagamento' => $quota->codicePagamento(),
                'bonifico' => $coordinate === null ? null : array_diff_key($coordinate, ['importo' => 1]),
            ], 'quota' => $this->esito($quota)]);
        });
    }

    /**
     * Dopo una scrittura: ciò che serve a chi l'ha fatta, senza i dati del
     * socio e le note, che chiedono quote:read.
     *
     * @return array<string, mixed>
     */
    private function esito(Quota $quota): array
    {
        return [
            'id' => $quota->id,
            'socio_id' => $quota->socio_id,
            'anno' => (int) $quota->anno,
            'tipo' => $quota->tipo,
            'importo' => number_format((float) $quota->importo, 2, '.', ''),
            'data_scadenza' => $quota->data_scadenza->toDateString(),
            'stato' => match (true) {
                $quota->isAnnullata() => Quota::STATO_ANNULLATA,
                $quota->isPagata() => Quota::STATO_PAGATA,
                default => Quota::STATO_DA_PAGARE,
            },
            'stato_calcolato' => $quota->statoCalcolato(),
            'data_pagamento' => $quota->data_pagamento?->toDateString(),
            'metodo_pagamento' => $quota->metodo_pagamento,
            'codice_pagamento' => $quota->codicePagamento(),
            'ricevuta_emessa' => Ricevuta::allTenants()->where('quota_id', $quota->id)->exists(),
        ];
    }

    /** @return array<string, Closure> */
    private function conRicevuta(): array
    {
        return ['ricevuta' => fn (Builder $q) => $q->withoutGlobalScope('associazione')];
    }

    /**
     * Il codice come arriva in una causale: maiuscole e spazi non contano.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function filtraCodice(Builder $query, mixed $codice): void
    {
        $query->where('codice_pagamento', is_string($codice) ? CalcoloQuota::normalizza($codice) : '');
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
     * filter[anno], filter[stato], filter[tipo], filter[categoria],
     * codice_pagamento e sort (anno, importo, data_scadenza).
     */
    public function index(Request $request): JsonResponse
    {
        $client = $this->apiClient($request);
        ['page' => $page, 'limit' => $limit] = $this->paginazione($request);

        $filtroAssoc = $client->filtroAssociazione($request->query('associazione_id'));
        $perCodice = $request->filled('codice_pagamento') || $request->filled('filter.codice_pagamento');

        try {
            $query = QueryBuilder::for(
                // Chi cerca il codice di un bonifico arrivato trova anche la quota di un socio nel cestino
                Quota::allTenants()
                    ->unless($perCodice, function (Builder $q): void {
                        $q->scopes('senzaCestinati');
                    })
                    ->when($filtroAssoc, fn (Builder $q) => $q->where('quote.associazione_id', $filtroAssoc)),
                $request
            )
                ->allowedFilters(...[
                    AllowedFilter::exact('anno'),
                    AllowedFilter::callback('stato', fn (Builder $q, mixed $valore) => $this->filtraStato($q, $valore)),
                    AllowedFilter::partial('tipo'),
                    // Modalità ASD/SSD: associativa, corso, carnet, centro_estivo
                    AllowedFilter::exact('categoria'),
                    AllowedFilter::callback('codice_pagamento', fn (Builder $q, mixed $valore) => $this->filtraCodice($q, $valore)),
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

        if ($request->filled('codice_pagamento')) {
            $this->filtraCodice($query, $request->query('codice_pagamento'));
        }

        $total = (clone $query)->count();

        $quote = $query
            ->with(array_filter([
                'socio' => fn ($q) => $q->withoutGlobalScope('associazione')->withTrashed(),
                $client->isGlobale() ? 'associazione:id,nome' : null,
            ]))
            ->withExists($this->conRicevuta())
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
     * Nelle risposte `stato` dice solo Pagata o Da Pagare, quindi il filtro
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
