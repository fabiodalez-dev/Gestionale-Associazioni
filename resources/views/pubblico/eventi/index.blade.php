@extends('pubblico.layouts.app')

@section('title', __('Eventi — ').$associazione->nome)

{{-- Canonical: l'elenco senza filtri, con ?page=N solo dalla seconda pagina --}}
@section('canonical', $eventi->currentPage() > 1 && ! $filtriAttivi ? route('pubblico.eventi.index', ['associazione' => $associazione->slug, 'page' => $eventi->currentPage()]) : route('pubblico.eventi.index', $associazione->slug))

@push('head')
    <link rel="alternate" type="text/calendar" title="{{ __('Calendario eventi — ').$associazione->nome }}" href="{{ route('pubblico.calendario.ics', $associazione->slug) }}">
@endpush

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Eventi'), 'url' => route('pubblico.eventi.index', $associazione->slug)],
    ]])

    <div class="d-flex justify-content-between flex-wrap align-items-center mb-4 gap-2">
        <h1 class="h3 mb-0">{{ __('Eventi in programma') }}</h1>
        @if (Route::has('pubblico.calendario'))
            <a href="{{ route('pubblico.calendario', ['associazione' => $associazione->slug] + \App\Support\PaginaIncorporata::versoIntera(request(), $associazione)) }}" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-calendar3 me-1"></i>{{ __('Calendario') }}
            </a>
        @endif
    </div>

    <form method="GET" action="{{ route('pubblico.eventi.index', $associazione->slug) }}" id="filtri-eventi" target="_self"
          class="card shadow-sm mb-4" style="border-radius: var(--ds-radius-lg);" role="search" aria-label="{{ __('Filtra gli eventi') }}">
        @foreach ($dentro as $nome => $valore)<input type="hidden" name="{{ $nome }}" value="{{ $valore }}">@endforeach
        <div class="card-body row g-2 align-items-end">
            <div class="col-12 col-lg-4">
                <label for="filtro-q" class="form-label small mb-1">{{ __('Cerca') }}</label>
                <input type="search" id="filtro-q" name="q" value="{{ $filtri['q'] }}" class="form-control"
                       placeholder="{{ __('Titolo, descrizione, luogo…') }}" maxlength="100" autocomplete="off">
            </div>
            <div class="col-6 col-lg-2">
                <label for="filtro-periodo" class="form-label small mb-1">{{ __('Quando') }}</label>
                <select id="filtro-periodo" name="periodo" class="form-select">
                    <option value="">{{ __('Sempre') }}</option>
                    <option value="settimana" @selected($filtri['periodo'] === 'settimana')>{{ __('Questa settimana') }}</option>
                    <option value="mese" @selected($filtri['periodo'] === 'mese')>{{ __('Questo mese') }}</option>
                    <option value="intervallo" @selected($filtri['periodo'] === 'intervallo')>{{ __('Tra due date') }}</option>
                </select>
            </div>
            <div class="col-6 col-lg-2">
                <label for="filtro-prezzo" class="form-label small mb-1">{{ __('Prezzo') }}</label>
                <select id="filtro-prezzo" name="prezzo" class="form-select">
                    <option value="">{{ __('Tutti') }}</option>
                    <option value="gratuiti" @selected($filtri['prezzo'] === 'gratuiti')>{{ __('Gratuiti') }}</option>
                    <option value="a_pagamento" @selected($filtri['prezzo'] === 'a_pagamento')>{{ __('A pagamento') }}</option>
                </select>
            </div>
            <div class="col-12 col-lg-2">
                <div class="form-check mb-lg-2">
                    <input class="form-check-input" type="checkbox" id="filtro-disponibili" name="disponibili" value="1" @checked($filtri['disponibili'])>
                    <label class="form-check-label small" for="filtro-disponibili">{{ __('Solo con posti liberi') }}</label>
                </div>
            </div>
            <div class="col-12 col-lg-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm flex-grow-1">
                    <i class="bi bi-funnel me-1"></i>{{ __('Filtra') }}
                </button>
                <a href="{{ route('pubblico.eventi.index', ['associazione' => $associazione->slug] + $dentro) }}" class="btn btn-outline-secondary btn-sm" data-azzera-filtri>{{ __('Azzera') }}</a>
            </div>
            <div class="col-12 row g-2 m-0 p-0" id="filtri-intervallo" @if ($filtri['periodo'] !== 'intervallo') hidden @endif>
                <div class="col-6 col-lg-3">
                    <label for="filtro-dal" class="form-label small mb-1">{{ __('Dal') }}</label>
                    <input type="date" id="filtro-dal" name="dal" value="{{ $filtri['dal'] }}" class="form-control">
                </div>
                <div class="col-6 col-lg-3">
                    <label for="filtro-al" class="form-label small mb-1">{{ __('Al') }}</label>
                    <input type="date" id="filtro-al" name="al" value="{{ $filtri['al'] }}" class="form-control">
                </div>
            </div>
        </div>
    </form>

    <p id="stato-elenco-eventi" class="visually-hidden" aria-live="polite" aria-atomic="true"></p>

    <div id="elenco-eventi">
        @include('pubblico.eventi._elenco')
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/catalogo-eventi.js') }}" defer></script>
@endpush
