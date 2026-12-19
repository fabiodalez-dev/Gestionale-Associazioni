@extends('layouts.app')

@section('title', 'Centri estivi - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-sun me-2"></i>Centri estivi</h1>
            <p class="text-muted mb-0">Periodi con posti e prezzo, servizi opzionali e iscrizioni dei soci con la quota da pagare.</p>
        </div>
        @can('create', App\Models\CentroEstivo::class)
            <a href="{{ route('centri-estivi.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo centro estivo</a>
        @endcan
    </div>

    <form method="GET" action="{{ route('centri-estivi.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-8 col-md-3">
            <label class="form-label small mb-1" for="stato">Stato</label>
            <select class="form-select form-select-sm" id="stato" name="stato">
                <option value="attivi" @selected($stato === 'attivi')>Attivi</option>
                <option value="non_attivi" @selected($stato === 'non_attivi')>Non attivi</option>
                <option value="tutti" @selected($stato === 'tutti')>Tutti</option>
            </select>
        </div>
        <div class="col-4 col-md-2">
            <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Filtra</button>
        </div>
    </form>

    @if ($centri->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-sun me-1"></i>Nessun centro estivo trovato.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Centro estivo</th>
                        <th>Anno</th>
                        <th>Date</th>
                        <th class="text-center">Periodi</th>
                        <th class="text-center">Iscritti</th>
                        <th class="text-center">Stato</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($centri as $c)
                        <tr>
                            <td><a href="{{ route('centri-estivi.show', $c) }}" class="fw-semibold">{{ $c->nome }}</a></td>
                            <td>{{ $c->anno }}</td>
                            <td class="text-nowrap">
                                @if ($c->periodi_min_data_inizio)
                                    {{ \Illuminate\Support\Carbon::parse($c->periodi_min_data_inizio)->format('d/m') }} – {{ \Illuminate\Support\Carbon::parse($c->periodi_max_data_fine)->format('d/m/Y') }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-center">{{ $c->periodi_count }}</td>
                            <td class="text-center">{{ $c->iscrizioni_attive_count }}</td>
                            <td class="text-center">
                                @if ($c->attivo)
                                    <span class="badge bg-success">Attivo</span>
                                @else
                                    <span class="badge bg-secondary">Non attivo</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $centri->links() }}
    @endif
@endsection
