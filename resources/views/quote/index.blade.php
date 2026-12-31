@extends('layouts.app')

@section('title', 'Quote Associative')

@section('content')
@php
    $euro = fn (float $v, int $dec = 2) => '€ '.number_format($v, $dec, ',', '.');
    $schede = ['Tutti' => 'Tutte', \App\Models\Quota::STATO_PAGATA => 'Pagate', \App\Models\Quota::STATO_DA_PAGARE => 'Da pagare', \App\Models\Quota::STATO_IN_SCADENZA => 'In scadenza', \App\Models\Quota::STATO_SCADUTA => 'Scadute']
        // Solo se ce ne sono: di solito nessuno le usa
        + ($conteggiStato[\App\Models\Quota::STATO_ANNULLATA] > 0 || $filtroStato === \App\Models\Quota::STATO_ANNULLATA ? [\App\Models\Quota::STATO_ANNULLATA => 'Annullate'] : []);
    $stripeOk = $gateway?->isStripeOperational() ?? false;
    $paypalOk = $gateway?->isPayPalOperational() ?? false;
@endphp

<div class="page-head">
    <div>
        <div class="crumb">Economia / <span>Quote e pagamenti</span></div>
        <h1>Quote e pagamenti</h1>
    </div>
    <div class="actions">
        <form method="GET" action="{{ route('quote.index') }}" class="m-0">
            <input type="hidden" name="status" value="{{ $filtroStato }}">
            <label class="visually-hidden" for="filterYear">Anno</label>
            <div class="filter-field">
                <span><i class="bi bi-calendar3 me-1"></i>Anno</span>
                <select name="year" id="filterYear" class="form-select" data-invio-automatico>
                    <option value="Tutti">Tutti</option>
                    @foreach ($anni as $anno)
                        <option value="{{ $anno }}" @selected((string) $filtroAnno === (string) $anno)>{{ $annoSociale->etichetta((int) $anno) }}</option>
                    @endforeach
                </select>
            </div>
            {{-- Categoria della quota: sociale o corsi e carnet.
                 Anche a corsi spenti se il filtro è attivo, per poterlo togliere --}}
            @if ($corsiAttivi || $filtroCategoria !== null)
                <label class="visually-hidden" for="filterCategoria">Categoria</label>
                <div class="filter-field">
                    <span><i class="bi bi-tag me-1"></i>Categoria</span>
                    <select name="categoria" id="filterCategoria" class="form-select" data-invio-automatico>
                        <option value="">Tutte</option>
                        @foreach (\App\Models\Quota::CATEGORIE as $valoreCategoria => $etichettaCategoria)
                            <option value="{{ $valoreCategoria }}" @selected($filtroCategoria === $valoreCategoria)>{{ $etichettaCategoria }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </form>
        <a href="{{ route('quote.export', $filtro->parametri()) }}" class="btn btn-outline-secondary"><i class="bi bi-download"></i>CSV</a>
        @can('registraPagamento', new \App\Models\Quota)
            @php
                $daVerificare = \App\Models\PagamentoDaVerificare::query()->daVerificare()->count();
            @endphp
            <a href="{{ route('quote.da-verificare') }}" class="btn btn-outline-secondary" data-da-verificare="{{ $daVerificare }}">
                <i class="bi bi-exclamation-diamond"></i>Da verificare
                @if ($daVerificare > 0)<span class="badge bg-warning text-dark ms-1">{{ $daVerificare }}</span>@endif
            </a>
        @endcan
        @can('viewAny', \App\Models\RiduzioneQuota::class)
            <a href="{{ route('quote.riduzioni.index') }}" class="btn btn-outline-secondary"><i class="bi bi-percent"></i>Riduzioni</a>
        @endcan
        @if (Route::has('solleciti-quote.index'))
            <a href="{{ route('solleciti-quote.index') }}" class="btn btn-outline-secondary"><i class="bi bi-bell"></i>Solleciti</a>
        @endif
        @can('create', \App\Models\Quota::class)
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#quotaModal" id="btnNuovaQuota">
                <i class="bi bi-plus-lg"></i>Nuova quota
            </button>
        @endcan
    </div>
</div>

@include('quote.partials.avviso-doppio')

<div class="kpi-strip mb-4">
    <div class="kpi-cell">
        <div><div class="kpi-big">{{ $euro($kpi['incassato'], 0) }}</div><div class="kpi-name">Incassato {{ $annoSociale->etichetta($kpi['anno']) }}</div>
            @if ($kpi['variazione'] !== null)
                <div class="kpi-note {{ $kpi['variazione'] >= 0 ? 'metric-up' : 'metric-down' }}">{{ $kpi['variazione'] >= 0 ? '+' : '' }}{{ number_format($kpi['variazione'], 1, ',', '.') }}% sul {{ $annoSociale->etichetta($kpi['anno'] - 1) }}</div>
            @else
                <div class="kpi-note text-muted">{{ $kpi['pagate'] }} {{ $kpi['pagate'] === 1 ? 'quota pagata' : 'quote pagate' }}</div>
            @endif
            @if (count($kpi['per_categoria']) > 0)
                <div class="kpi-note text-muted" data-incassato-categorie>
                    @foreach ($kpi['per_categoria'] as $categoriaKpi => $totaleCategoria)
                        <span class="text-nowrap" data-incassato-categoria="{{ $categoriaKpi }}">{{ \App\Models\Quota::CATEGORIE[$categoriaKpi] ?? $categoriaKpi }} {{ $euro($totaleCategoria, 0) }}</span>@if (! $loop->last) · @endif
                    @endforeach
                </div>
            @endif
        </div>
        <span class="icon-tile tone-ok"><i class="bi bi-currency-euro"></i></span>
    </div>
    <div class="kpi-cell">
        <div><div class="kpi-big">{{ $euro($kpi['da_incassare'], 0) }}</div><div class="kpi-name">Da incassare</div><div class="kpi-note text-warning">{{ $kpi['aperte'] }} {{ $kpi['aperte'] === 1 ? 'quota aperta' : 'quote aperte' }}</div></div>
        <span class="icon-tile tone-1"><i class="bi bi-clock-history"></i></span>
    </div>
    <div class="kpi-cell">
        <div><div class="kpi-big">{{ $euro($kpi['scadute'], 0) }}</div><div class="kpi-name">Scadute non pagate</div>
            <div class="kpi-note text-danger">
                @if ($kpi['numero_scadute'] > 0 && Route::has('solleciti-quote.index'))
                    <a class="text-danger" href="{{ route('solleciti-quote.index') }}">{{ $kpi['numero_scadute'] }} da sollecitare</a>
                @else
                    {{ $kpi['numero_scadute'] }} scadute
                @endif
            </div>
        </div>
        <span class="icon-tile tone-danger"><i class="bi bi-exclamation-triangle"></i></span>
    </div>
    <div class="kpi-cell">
        <div><div class="kpi-big">{{ number_format($kpi['pagate'], 0, ',', '.') }}</div><div class="kpi-name">Pagamenti {{ $annoSociale->scritto($kpi['anno']) }}</div><div class="kpi-note text-info">{{ $kpi['online'] }} online o con carta</div></div>
        <span class="icon-tile tone-2"><i class="bi bi-receipt"></i></span>
    </div>
</div>

@include('quote.partials.avviso-link')

<div class="row g-4">
    <div class="col-xl-8">
        <div class="list-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-4 pt-3 pb-2">
                <h2 class="h6 m-0">Transazioni</h2>
                <nav class="segmented" aria-label="Filtra per stato">
                    @foreach ($schede as $valore => $etichetta)
                        <a href="{{ route('quote.index', array_filter(['year' => $filtroAnno, 'status' => $valore, 'categoria' => $filtroCategoria])) }}" class="{{ $filtroStato === $valore ? 'active' : '' }}">
                            {{ $etichetta }} <span class="badge-count">{{ $conteggiStato[$valore] ?? 0 }}</span>
                        </a>
                    @endforeach
                </nav>
            </div>
            <input type="hidden" id="filterStatus" value="{{ $filtroStato }}">

            {{-- Viste salvate (f.5 piano "Gestione 2" — modulo operativita) --}}
            <div class="px-4 pb-2">
                @includeIf('operativita._viste-salvate', ['scope' => 'quote', 'vsRoute' => 'quote.index', 'vsRouteParams' => []])
            </div>

            @if ($quote->isEmpty())
                <div class="empty-state">
                    <span class="icon-tile tone-4"><i class="bi bi-wallet2"></i></span>
                    <h3>Nessuna quota trovata</h3>
                    <p class="mb-0">Cambia anno o stato, oppure crea una nuova quota.</p>
                </div>
            @else
                @include('quote.partials.elenco', ['quote' => $quote])

                @if ($quote->hasPages())
                    <div class="list-foot">{{ $quote->links() }}</div>
                @endif
            @endif
        </div>
    </div>

    <div class="col-xl-4 d-flex flex-column gap-4">
        <div class="card">
            <div class="card-head pb-3">
                <h2>Listino quote {{ $annoSociale->scritto($kpi['anno']) }}</h2>
                @if (Route::has('tipi-socio.index') && auth()->user()?->can('viewAny', \App\Models\TipoSocio::class))
                    <a href="{{ route('tipi-socio.index') }}">Modifica</a>
                @endif
            </div>
            <div class="px-4 pb-4 d-flex flex-column gap-2">
                @if ($costoBase !== null)
                    <div class="price-row">
                        <div><div class="text-body fw-medium">Quota standard</div><div class="who-sub">Associazione · usata se il tipo socio non ha un prezzo</div></div>
                        <span class="price">{{ $euro((float) $costoBase) }}</span>
                    </div>
                @endif
                @forelse ($listino as $tipo)
                    <div class="price-row">
                        <div><div class="text-body fw-medium">{{ $tipo->nome }}</div><div class="who-sub">Tipo socio</div></div>
                        <span class="price">{{ $tipo->costo_tessera !== null ? $euro((float) $tipo->costo_tessera) : '—' }}</span>
                    </div>
                @empty
                    @if ($costoBase === null)
                        <p class="text-muted small mb-0">Nessun prezzo definito. Imposta il costo della tessera nei tipi socio o nelle impostazioni dell'associazione.</p>
                    @endif
                @endforelse
            </div>
        </div>

        <div class="card">
            <div class="card-head pb-3">
                <h2>Metodi di incasso</h2>
                @can('gestisciImpostazioni', \App\Models\Quota::class)
                    <a href="{{ route('quote.impostazioni.edit') }}">Impostazioni</a>
                @endcan
            </div>
            <ul class="panel-list">
                <li>
                    <div class="who-cell"><span class="method-tile">STR</span><div><div class="text-body fw-medium">Carte e Apple Pay</div><div class="who-sub">Stripe</div></div></div>
                    <span class="badge {{ $stripeOk ? 'bg-success' : 'bg-secondary' }}">{{ $stripeOk ? 'Attivo' : 'Da collegare' }}</span>
                </li>
                <li>
                    <div class="who-cell"><span class="method-tile">PP</span><div><div class="text-body fw-medium">PayPal</div><div class="who-sub">{{ $gateway?->paypal_mode === 'live' ? 'Conto reale' : 'Ambiente di prova' }}</div></div></div>
                    <span class="badge {{ $paypalOk ? 'bg-success' : 'bg-secondary' }}">{{ $paypalOk ? 'Attivo' : 'Da collegare' }}</span>
                </li>
                <li>
                    <div class="who-cell"><span class="method-tile">SAT</span><div><div class="text-body fw-medium">Satispay</div><div class="who-sub">Conto Business</div></div></div>
                    <span class="badge {{ $hasSatispay ? 'bg-success' : 'bg-secondary' }}">{{ $hasSatispay ? 'Attivo' : 'Da collegare' }}</span>
                </li>
                <li>
                    <div class="who-cell"><span class="method-tile">BON</span><div><div class="text-body fw-medium">Bonifico</div><div class="who-sub">Registrato a mano dalla segreteria</div></div></div>
                    <span class="badge bg-success">Attivo</span>
                </li>
                <li>
                    <div class="who-cell"><span class="method-tile">CASH</span><div><div class="text-body fw-medium">Contanti</div><div class="who-sub">Con ricevuta PDF</div></div></div>
                    <span class="badge bg-success">Attivo</span>
                </li>
            </ul>
        </div>
    </div>
</div>

@include('quote.partials.modali')
@endsection
