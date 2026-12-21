@extends('layouts.app')

@section('title', 'Certificati medici - '.session('app_name', config('app.name')))

@section('content')
@php
    // Ricerca da conservare nei link: anche "0" (array_filter la toglierebbe)
    $filtroCerca = $cerca !== '' ? ['cerca' => $cerca] : [];
    $filtriAttivi = ($stato !== null ? ['stato' => $stato] : []) + $filtroCerca;
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-heart-pulse me-2"></i>Certificati medici</h1>
        <p class="text-muted mb-0">Stato del certificato dei {{ $totale }} {{ $totale === 1 ? 'socio attivo' : 'soci attivi' }}. Il certificato si carica dalla scheda del socio, tab Documenti.</p>
    </div>
    <a href="{{ route('certificati-medici.export', $filtriAttivi) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Esporta CSV</a>
</div>

@include('partials.flash')

<div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="Filtra per stato">
    <a href="{{ route('certificati-medici.index', $filtroCerca) }}"
       class="btn btn-sm {{ $stato === null ? 'btn-primary' : 'btn-outline-secondary' }}">Tutti <span class="ms-1">{{ $totale }}</span></a>
    @foreach (['scaduto', 'mancante', 'da_verificare', 'in_scadenza', 'valido', 'esente'] as $chiave)
        <a href="{{ route('certificati-medici.index', ['stato' => $chiave] + $filtroCerca) }}"
           class="btn btn-sm {{ $stato === $chiave ? 'btn-primary' : 'btn-outline-secondary' }}" data-stato="{{ $chiave }}">
            {{ $etichette[$chiave] }} <span class="ms-1">{{ $conteggi[$chiave] }}</span>
        </a>
    @endforeach
</div>

<form method="GET" action="{{ route('certificati-medici.index') }}" class="row g-2 mb-3">
    @if ($stato)
        <input type="hidden" name="stato" value="{{ $stato }}">
    @endif
    <div class="col-md-5">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" name="cerca" value="{{ $cerca }}" placeholder="Cerca per nome, cognome o numero socio" aria-label="Cerca socio">
        </div>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-outline-primary">Cerca</button>
        @if ($filtriAttivi !== [])
            <a href="{{ route('certificati-medici.index') }}" class="btn btn-outline-secondary">Azzera</a>
        @endif
    </div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>Socio</th>
                <th>Stato</th>
                <th>Tipo</th>
                <th>Rilascio</th>
                <th>Scadenza</th>
                <th class="text-end">Azioni</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($righe as $riga)
                @php
                    $socio = $riga->socio;
                    $documento = $riga->documento;
                @endphp
                <tr>
                    <td>
                        <a href="{{ route('soci.show', [$socio, 'tab' => 'documenti']) }}" class="fw-medium">{{ $socio->cognome }} {{ $socio->nome }}</a>
                        <span class="text-muted small ms-1">n. {{ $socio->numero_socio }}</span>
                    </td>
                    <td><span class="badge {{ $badge[$riga->stato] }}">{{ $etichette[$riga->stato] }}</span></td>
                    <td>{{ $documento?->etichettaSottotipo() ?? '—' }}</td>
                    <td class="text-nowrap">{{ $documento?->data_rilascio?->format('d/m/Y') ?? '—' }}</td>
                    <td class="text-nowrap">{{ $documento?->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                    <td class="text-end text-nowrap">
                        @if ($riga->stato === 'da_verificare' && $documento)
                            @can('create', \App\Models\DocumentoSocio::class)
                                <form method="POST" action="{{ route('certificati-medici.verifica', $documento) }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-success" data-verifica-certificato aria-label="Segna come verificato il certificato di {{ $socio->nome_completo }}">
                                        <i class="bi bi-check2 me-1"></i>Verificato
                                    </button>
                                </form>
                            @endcan
                        @endif
                        @if ($documento)
                            <a href="{{ route('soci.documenti.download', [$socio, $documento]) }}" class="btn btn-sm btn-outline-primary" title="Scarica il certificato" aria-label="Scarica il certificato di {{ $socio->nome_completo }}">
                                <i class="bi bi-download"></i>
                            </a>
                        @endif
                        <a href="{{ route('soci.show', [$socio, 'tab' => 'documenti']) }}" class="btn btn-sm btn-outline-secondary" title="Carica un certificato" aria-label="Carica un certificato per {{ $socio->nome_completo }}">
                            <i class="bi bi-upload"></i>
                        </a>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                        {{ $filtriAttivi !== [] ? 'Nessun socio corrisponde ai filtri.' : 'Nessun socio attivo.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($righe->hasPages())
    <div class="mt-3">{{ $righe->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
