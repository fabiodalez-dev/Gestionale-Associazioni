@extends('layouts.app')

@section('title', 'Tesseramenti sportivi - '.session('app_name', config('app.name')))

@section('content')
@php
    $filtriAttivi = array_filter([
        'stagione' => $stagione,
        'cerca' => $cerca !== '' ? $cerca : null,
        'affiliazione' => $affiliazioneId,
    ]);
    $etichettaStagione = $annoSociale->etichetta($stagione);
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-person-badge me-2"></i>Tesseramenti sportivi</h1>
        <p class="text-muted mb-0">
            {{ $tesseramenti->total() }} {{ $tesseramenti->total() === 1 ? 'tesseramento' : 'tesseramenti' }} per {{ $annoSociale->stagionale() ? 'la stagione' : "l'anno" }} {{ $etichettaStagione }}, di cui {{ $totaleAgonisti }} agonistici.
            Si registrano dalla scheda del socio, tab Sport.
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('tesseramenti-sportivi.export', $filtriAttivi) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Esporta CSV</a>
        @include('soci.modelli-esportazione._menu', ['rotta' => 'tesseramenti-sportivi.export', 'parametri' => $filtriAttivi])
    </div>
</div>

<form method="GET" action="{{ route('tesseramenti-sportivi.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label class="visually-hidden" for="filtroStagione">{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }}</label>
        <select class="form-select" id="filtroStagione" name="stagione" data-invio-automatico>
            @foreach ($stagioni as $s)
                <option value="{{ $s }}" @selected($s === $stagione)>{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }} {{ $annoSociale->etichetta($s) }}</option>
            @endforeach
        </select>
    </div>
    @if ($affiliazioni->isNotEmpty())
        <div class="col-auto">
            <label class="visually-hidden" for="filtroAffiliazione">Affiliazione</label>
            <select class="form-select" id="filtroAffiliazione" name="affiliazione" data-invio-automatico>
                <option value="">Tutti gli enti</option>
                @foreach ($affiliazioni as $affiliazione)
                    <option value="{{ $affiliazione->id }}" @selected($affiliazioneId === $affiliazione->id)>{{ $affiliazione->etichetta() }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div class="col-md-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" name="cerca" value="{{ $cerca }}" placeholder="Cerca per socio, numero tessera o disciplina" aria-label="Cerca">
        </div>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-outline-primary">Cerca</button>
        @if ($cerca !== '' || $affiliazioneId !== null)
            <a href="{{ route('tesseramenti-sportivi.index', ['stagione' => $stagione]) }}" class="btn btn-outline-secondary">Azzera</a>
        @endif
    </div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>Socio</th>
                <th>Ente</th>
                <th>Numero tessera</th>
                <th>Disciplina</th>
                <th>Qualifica</th>
                <th>Scadenza</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($tesseramenti as $tesseramento)
                @php $socio = $tesseramento->socio; @endphp
                <tr>
                    <td>
                        @if ($socio)
                            <a href="{{ route('soci.show', [$socio, 'tab' => 'sport']) }}" class="fw-medium">{{ $socio->cognome }} {{ $socio->nome }}</a>
                            <span class="text-muted small ms-1">n. {{ $socio->numero_socio }}</span>
                            @if ($socio->qualifica === \App\Models\Socio::QUALIFICA_TESSERATO)
                                <span class="badge bg-light text-dark border ms-1">Solo tesserato</span>
                            @endif
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $tesseramento->ente_nome }}</td>
                    <td>{{ $tesseramento->numero_tessera ?? '—' }}</td>
                    <td>{{ $tesseramento->disciplina ?? '—' }}</td>
                    <td>
                        {{ $tesseramento->etichettaQualifica() }}
                        @if ($tesseramento->agonista)
                            <span class="badge bg-light text-dark border ms-1">Agonista</span>
                        @endif
                    </td>
                    <td class="text-nowrap">{{ $tesseramento->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                        {{ $cerca !== '' || $affiliazioneId !== null ? 'Nessun tesseramento corrisponde ai filtri.' : 'Nessun tesseramento sportivo per '.($annoSociale->stagionale() ? 'la stagione ' : "l'anno ").$etichettaStagione.'.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($tesseramenti->hasPages())
    <div class="mt-3">{{ $tesseramenti->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
