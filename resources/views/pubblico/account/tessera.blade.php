@extends('pubblico.layouts.app')

@section('title', __('Tessera e quote — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-4">{{ $tutela ? __('Tessera e quote di ').$socio->nome_completo : __('Tessera e quote') }}</h1>

    @include('pubblico.account._nav')
    @if ($tutela)
        @include('pubblico.account._tutela-nav')
    @endif

    <div class="row g-4">
        {{-- Tessera attiva con QR --}}
        <div class="col-12 col-lg-5">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-card-heading me-1"></i>{{ $tutela ? __('Tessera') : __('La mia tessera') }}</div>
                <div class="card-body text-center">
                    @if ($tessera !== null)
                        <div class="fw-semibold fs-5">{{ $socio->nome }} {{ $socio->cognome }}</div>
                        <div class="text-muted small mb-3">
                            {{ __('Tessera n.') }} <span class="font-monospace">{{ $tessera->numero_tessera }}</span>
                            &middot; {{ __('anno :anno_validita', ['anno_validita' => $tessera->annoScritto()]) }}
                        </div>
                        @if ($tesseraQr !== null)
                            <img src="{{ $tesseraQr }}" alt="{{ __('QR tessera :numero_tessera', ['numero_tessera' => $tessera->numero_tessera]) }}"
                                 class="img-fluid bg-white p-2 rounded border mb-3" style="max-width: 220px;">
                            <p class="text-muted small mb-0">{{ __('Mostra questo QR per il check-in da socio.') }}</p>
                        @endif
                        <div class="small text-muted mt-2">
                            {{ __('Valida fino al :data', ['data' => $tessera->data_scadenza?->format('d/m/Y')]) }}
                        </div>
                    @else
                        <p class="text-muted py-4 mb-0">
                            <i class="bi bi-card-heading display-6 d-block mb-2 opacity-50"></i>
                            {{ __('Nessuna tessera attiva al momento.') }}
                        </p>
                    @endif

                    {{-- Rinnovo self-service (f.1 piano Vita sociale — modulo rinnovi) --}}
                    @include('rinnovi.partials.btn-rinnova-account', ['associazione' => $associazione, 'socio' => $socio])
                </div>
            </div>
        </div>

        {{-- Quote con link pagamento --}}
        <div class="col-12 col-lg-7">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-cash-coin me-1"></i>{{ $tutela ? __('Quote') : __('Le mie quote') }}</div>
                <div class="card-body p-0">
                    @if ($quote->isEmpty())
                        <p class="text-muted text-center py-4 mb-0">{{ __('Nessuna quota registrata.') }}</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>{{ __('Anno') }}</th>
                                        <th>{{ __('Tipo') }}</th>
                                        <th>{{ __('Importo') }}</th>
                                        <th>{{ __('Scadenza') }}</th>
                                        <th>{{ __('Stato') }}</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($quote as $quota)
                                        @php $stato = $quota->statoCalcolato($giorniPreavviso); @endphp
                                        <tr>
                                            <td>{{ $quota->annoScritto() }}</td>
                                            <td>{{ $quota->tipo }}</td>
                                            <td class="text-nowrap">&euro; {{ number_format((float) $quota->importo, 2, ',', '.') }}</td>
                                            <td class="text-nowrap">{{ $quota->data_scadenza?->format('d/m/Y') }}</td>
                                            <td>
                                                @if ($stato === \App\Models\Quota::STATO_PAGATA)
                                                    <span class="badge text-bg-success">{{ __('Pagata') }}</span>
                                                @elseif ($stato === \App\Models\Quota::STATO_SCADUTA)
                                                    <span class="badge text-bg-danger">{{ __('Scaduta') }}</span>
                                                @elseif ($stato === \App\Models\Quota::STATO_IN_SCADENZA)
                                                    <span class="badge text-bg-warning">{{ __('In scadenza') }}</span>
                                                @else
                                                    <span class="badge text-bg-secondary">{{ __('Da pagare') }}</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                @if ($linkPagamento->has($quota->id))
                                                    <a href="{{ $linkPagamento->get($quota->id) }}" class="btn btn-sm btn-primary">
                                                        <i class="bi bi-credit-card me-1"></i>{{ __('Paga ora') }}
                                                    </a>
                                                @endif
                                                @if ($quota->isPagata() && \Illuminate\Support\Facades\Route::has('pubblico.account.quote.ricevuta'))
                                                    <a href="{{ $tutela ? route('pubblico.account.tutele.ricevuta', [$associazione->slug, $tutela, $quota]) : route('pubblico.account.quote.ricevuta', [$associazione->slug, $quota]) }}"
                                                       class="btn btn-sm btn-outline-secondary">
                                                        <i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Ricevuta') }}
                                                    </a>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        @if ($attestati->isNotEmpty())
            <div class="col-12">
                <div class="card">
                    <div class="card-header fw-semibold"><i class="bi bi-award me-1"></i>{{ __('Attestati di partecipazione') }}</div>
                    <ul class="list-group list-group-flush">
                        @foreach ($attestati as $attestato)
                            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div>{{ $attestato->titolo }}<div class="small text-muted">{{ $attestato->data_al->format('d/m/Y') }}</div></div>
                                <a href="{{ $tutela ? route('pubblico.account.tutele.attestato', [$associazione->slug, $tutela, $attestato->id]) : route('pubblico.account.attestato', [$associazione->slug, $attestato->id]) }}"
                                   class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Scarica l\'attestato') }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    </div>
@endsection
