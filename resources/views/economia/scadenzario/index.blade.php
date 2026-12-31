@extends('layouts.app')

@section('title', 'Scadenzario')

@php
    $tipoBadge = [
        'quota' => ['credit-card', 'info', 'Quota'],
        'documento' => ['file-earmark', 'warning', 'Documento'],
        'carica' => ['person-badge', 'primary', 'Mandato'],
        'scadenza' => ['calendar-check', 'secondary', 'Scadenza'],
    ] + $badgeFonti;
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar-week me-2"></i>Scadenzario</h1>
</div>

<p class="text-muted">
    Vista unificata di tutte le scadenze: quote da pagare, documenti dei soci,
    mandati delle cariche sociali, fatture, adempimenti e scadenze personalizzate.
</p>

<form method="GET" action="{{ route('scadenzario.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label for="filtroTipo" class="form-label mb-0 small text-muted">Tipo</label>
        <select name="tipo" id="filtroTipo" class="form-select">
            <option value="">Tutti</option>
            <option value="quota" @selected($filtroTipo === 'quota')>Quote</option>
            <option value="documento" @selected($filtroTipo === 'documento')>Documenti socio</option>
            <option value="carica" @selected($filtroTipo === 'carica')>Mandati cariche</option>
            <option value="scadenza" @selected($filtroTipo === 'scadenza')>Scadenze custom</option>
            @foreach ($badgeFonti as $chiave => $badge)
                <option value="{{ $chiave }}" @selected($filtroTipo === $chiave)>{{ $badge[2] }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-auto">
        <label for="filtroDal" class="form-label mb-0 small text-muted">Dal</label>
        <input type="date" name="dal" id="filtroDal" class="form-control" value="{{ $dal->toDateString() }}">
    </div>
    <div class="col-auto">
        <label for="filtroAl" class="form-label mb-0 small text-muted">Al</label>
        <input type="date" name="al" id="filtroAl" class="form-control" value="{{ $al->toDateString() }}">
    </div>
    <div class="col-auto align-self-end">
        <button type="submit" class="btn btn-outline-primary"><i class="bi bi-funnel me-1"></i>Filtra</button>
        <a href="{{ route('scadenzario.index') }}" class="btn btn-outline-secondary">Azzera</a>
    </div>
</form>

{{-- Prima del periodo scelto, ma ancora da incassare: si vedono sempre --}}
@if ($arretrati['numero'] > 0)
    <details class="card mb-3" data-arretrati="{{ $arretrati['numero'] }}" @if ($arretrati['numero'] <= 10) open @endif>
        <summary class="card-header text-danger">
            <i class="bi bi-exclamation-triangle me-1"></i>Pagamenti scaduti prima del {{ $arretrati['prima']->format('d/m/Y') }}: {{ $arretrati['numero'] }}, € {{ number_format($arretrati['importo'], 2, ',', '.') }}
        </summary>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="visually-hidden">
                    <tr><th>Data</th><th>Tipo</th><th>Titolo</th><th>Dettaglio</th><th>Apri</th></tr>
                </thead>
                <tbody>
                    @foreach ($arretrati['voci'] as $voce)
                        @include('economia.scadenzario._riga')
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($arretrati['numero'] > $arretrati['voci']->count())
            <div class="card-footer small text-muted">Qui i {{ $arretrati['voci']->count() }} più vecchi. @can('viewAny', \App\Models\Quota::class)<a href="{{ route('solleciti-quote.index') }}">Vedi tutte le quote da sollecitare</a>@endcan</div>
        @endif
    </details>
@endif

<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>Data</th>
                <th>Tipo</th>
                <th>Titolo</th>
                <th>Dettaglio</th>
                <th class="text-end"></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($voci as $voce)
                @include('economia.scadenzario._riga')
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Nessuna scadenza nel periodo selezionato.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- Adempimenti ricorrenti (f.20 — piano "Organizzazione 3"): checklist per
     anno dentro lo Scadenzario esistente. La sezione è autonoma e si carica
     solo se il modulo riunioni-decisioni è presente. --}}
@includeIf('struttura.adempimenti._scadenzario_section')
@endsection
