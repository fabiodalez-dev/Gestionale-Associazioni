@extends('layouts.app')

@section('title', 'Corsi - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-trophy me-2"></i>Corsi</h1>
            <p class="text-muted mb-0">Corsi sportivi con i piani tariffari e gli iscritti.</p>
        </div>
        @can('create', App\Models\Corso::class)
            <a href="{{ route('corsi.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo corso</a>
        @endcan
    </div>

    <form method="GET" action="{{ route('corsi.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-12 col-md-4">
            <label class="form-label small mb-1" for="cerca">Cerca</label>
            <input type="search" class="form-control form-control-sm" id="cerca" name="cerca" value="{{ $cerca }}" placeholder="Nome del corso o disciplina">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="stagione">Stagione</label>
            <select class="form-select form-select-sm" id="stagione" name="stagione">
                <option value="">Tutte</option>
                @foreach ($stagioni as $s)
                    <option value="{{ $s }}" @selected($stagione === $s)>{{ $s }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="stato">Stato</label>
            <select class="form-select form-select-sm" id="stato" name="stato">
                <option value="attivi" @selected($stato === 'attivi')>Attivi</option>
                <option value="non_attivi" @selected($stato === 'non_attivi')>Non attivi</option>
                <option value="tutti" @selected($stato === 'tutti')>Tutti</option>
            </select>
        </div>
        <div class="col-12 col-md-2">
            <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Filtra</button>
        </div>
    </form>

    @if ($corsi->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-trophy me-1"></i>Nessun corso trovato.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Corso</th>
                        <th>Stagione</th>
                        <th>Istruttore</th>
                        <th class="text-center">Iscritti</th>
                        <th class="text-center">Stato</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($corsi as $c)
                        <tr>
                            <td>
                                <a href="{{ route('corsi.show', $c) }}" class="fw-semibold">{{ $c->nome }}</a>
                                <div class="small text-muted">{{ $c->disciplina }}</div>
                            </td>
                            <td class="text-nowrap">{{ $c->stagione }}</td>
                            <td>{{ $c->istruttore?->nome_completo ?? '—' }}</td>
                            <td class="text-center text-nowrap">
                                {{ $c->iscrizioni_attive_count }}@if ($c->posti_massimi !== null) / {{ $c->posti_massimi }}@endif
                                @if ($c->posti_massimi !== null && $c->iscrizioni_attive_count >= $c->posti_massimi)
                                    <span class="badge bg-warning text-dark ms-1">Completo</span>
                                @endif
                            </td>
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

        {{ $corsi->links() }}
    @endif
@endsection
