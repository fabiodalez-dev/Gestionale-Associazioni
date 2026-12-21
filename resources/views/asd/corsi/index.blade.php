@extends('layouts.app')

@section('title', 'Corsi - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-calendar2-week me-2"></i>Corsi</h1>
        <p class="text-muted mb-0">Corsi e centri estivi con lezioni, iscritti e piani di abbonamento.</p>
    </div>
    @can('create', \App\Models\Corso::class)
        <a href="{{ route('corsi.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo corso</a>
    @endcan
</div>

<form method="GET" action="{{ route('corsi.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label class="visually-hidden" for="filtroStato">Stato</label>
        <select class="form-select" id="filtroStato" name="stato" data-invio-automatico>
            <option value="">Attivi e in bozza</option>
            @foreach (\App\Models\Corso::STATI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected($stato === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-auto">
        <label class="visually-hidden" for="filtroTipo">Tipo</label>
        <select class="form-select" id="filtroTipo" name="tipo" data-invio-automatico>
            <option value="">Corsi e centri estivi</option>
            @foreach (\App\Models\Corso::TIPI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected($tipo === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" name="cerca" value="{{ $cerca }}" placeholder="Cerca per nome o disciplina" aria-label="Cerca">
        </div>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-outline-primary">Cerca</button>
    </div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>Corso</th>
                <th>{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }}</th>
                <th>Periodo</th>
                <th class="text-end">Iscritti</th>
                <th class="text-end">Lezioni</th>
                <th>Stato</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($corsi as $corso)
                <tr>
                    <td>
                        <a href="{{ route('corsi.show', $corso) }}" class="fw-medium">{{ $corso->nome }}</a>
                        @if ($corso->isCentroEstivo())
                            <span class="badge bg-light text-dark border ms-1">Centro estivo</span>
                        @endif
                        <div class="small text-muted">
                            {{ collect([$corso->disciplina, $corso->sede?->nome])->filter()->implode(' · ') ?: '—' }}
                        </div>
                    </td>
                    <td class="text-nowrap">{{ $corso->stagione ? $annoSociale->etichetta((int) $corso->stagione) : '—' }}</td>
                    <td class="text-nowrap small">
                        @if ($corso->data_inizio || $corso->data_fine)
                            {{ $corso->data_inizio?->format('d/m/Y') ?? '…' }} – {{ $corso->data_fine?->format('d/m/Y') ?? '…' }}
                        @else
                            —
                        @endif
                    </td>
                    <td class="text-end text-nowrap">
                        {{ $corso->iscritti_count }}{{ $corso->capienza ? ' / '.$corso->capienza : '' }}
                        @if ($corso->in_attesa_count > 0)
                            <div class="small text-muted">{{ $corso->in_attesa_count }} in attesa</div>
                        @endif
                    </td>
                    <td class="text-end">{{ $corso->lezioni_count }}</td>
                    <td>
                        <span class="badge {{ $corso->stato === \App\Models\Corso::STATO_ATTIVO ? 'bg-success' : 'bg-secondary' }}">{{ $corso->etichettaStato() }}</span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                        {{ $cerca !== '' || $stato !== '' || $tipo !== '' ? 'Nessun corso corrisponde ai filtri.' : 'Nessun corso: creane uno per generare le lezioni e iscrivere i soci.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($corsi->hasPages())
    <div class="mt-3">{{ $corsi->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
