@extends('layouts.app')

@section('title', \App\Support\ParolaDocente::in('Istruttori - ').session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-person-video3 me-2"></i>{{ \App\Support\ParolaDocente::in('Istruttori') }}</h1>
        <p class="text-muted mb-0">{{ \App\Support\ParolaDocente::in('Istruttori e allenatori con i corsi assegnati, le ore e i compensi.') }}</p>
    </div>
    <div class="d-flex gap-2">
        @can('viewAny', \App\Models\CompensoIstruttore::class)
            <a href="{{ route('compensi-istruttori.index') }}" class="btn btn-outline-secondary"><i class="bi bi-cash-stack me-1"></i>Compensi</a>
        @endcan
        @can('create', \App\Models\Istruttore::class)
            <a href="{{ route('istruttori.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>{{ \App\Support\ParolaDocente::in('Nuovo istruttore') }}</a>
        @endcan
    </div>
</div>

<form method="GET" action="{{ route('istruttori.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label class="visually-hidden" for="filtroStatoIstruttori">Stato</label>
        <select class="form-select" id="filtroStatoIstruttori" name="stato" data-invio-automatico>
            <option value="attivi" @selected($stato === 'attivi')>Attivi</option>
            <option value="non_attivi" @selected($stato === 'non_attivi')>Non attivi</option>
            <option value="tutti" @selected(! in_array($stato, ['attivi', 'non_attivi'], true))>Tutti</option>
        </select>
    </div>
    <div class="col-md-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" name="cerca" value="{{ $cerca }}" placeholder="Cerca per nome o qualifica" aria-label="Cerca">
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
                <th>{{ \App\Support\ParolaDocente::in('Istruttore') }}</th>
                <th>Qualifica</th>
                <th>Compenso</th>
                <th class="text-end">Corsi</th>
                <th class="text-end">Ore da liquidare</th>
                <th>Stato</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($istruttori as $istruttore)
                <tr>
                    <td><a href="{{ route('istruttori.show', $istruttore) }}">{{ $istruttore->cognome }} {{ $istruttore->nome }}</a>@if ($istruttore->proposte_in_attesa > 0) <span class="badge text-bg-warning">{{ $istruttore->proposte_in_attesa }} {{ $istruttore->proposte_in_attesa === 1 ? 'proposta' : 'proposte' }} di ore</span>@endif</td>
                    <td>{{ $istruttore->qualifica ?? '—' }}</td>
                    <td class="small">{{ $istruttore->etichettaCompenso() }}<span class="text-muted"> · {{ $istruttore->descrizioneTariffa() }}</span></td>
                    <td class="text-end">{{ $istruttore->assegnazioni_count }}</td>
                    <td class="text-end text-nowrap">{{ number_format((float) $istruttore->ore_da_liquidare, 2, ',', '.') }}</td>
                    <td>
                        <span class="badge {{ $istruttore->attivo ? 'bg-success' : 'bg-secondary' }}">{{ $istruttore->attivo ? 'Attivo' : 'Non attivo' }}</span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>{{ \App\Support\ParolaDocente::in('Nessun istruttore.') }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($istruttori->hasPages())
    <div class="mt-3">{{ $istruttori->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
