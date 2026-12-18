@extends('layouts.app')

@section('title', 'Istruttori - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-person-video3 me-2"></i>Istruttori</h1>
            <p class="text-muted mb-0">Istruttori e tecnici con la tariffa oraria e il registro delle ore.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('istruttori.riepilogo') }}" class="btn btn-outline-secondary"><i class="bi bi-calculator me-1"></i>Riepilogo compensi</a>
            @can('create', App\Models\Istruttore::class)
                <a href="{{ route('istruttori.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo istruttore</a>
            @endcan
        </div>
    </div>

    <form method="GET" action="{{ route('istruttori.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-12 col-md-5">
            <label class="form-label small mb-1" for="cerca">Cerca</label>
            <input type="search" class="form-control form-control-sm" id="cerca" name="cerca" value="{{ $cerca }}" placeholder="Nome, cognome, qualifica o disciplina">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="stato">Stato</label>
            <select class="form-select form-select-sm" id="stato" name="stato">
                <option value="attivi" @selected($stato === 'attivi')>Attivi</option>
                <option value="non_attivi" @selected($stato === 'non_attivi')>Non attivi</option>
                <option value="tutti" @selected($stato === 'tutti')>Tutti</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Filtra</button>
        </div>
    </form>

    @if ($istruttori->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-person-video3 me-1"></i>Nessun istruttore trovato.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Istruttore</th>
                        <th>Qualifica</th>
                        <th>Disciplina</th>
                        <th class="text-end">Tariffa oraria</th>
                        <th class="text-center">Stato</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($istruttori as $i)
                        <tr>
                            <td>
                                <a href="{{ route('istruttori.show', $i) }}" class="fw-semibold">{{ $i->nome_completo }}</a>
                                @if ($i->socio)
                                    <div class="small text-muted"><i class="bi bi-person-badge me-1"></i>Socio</div>
                                @endif
                            </td>
                            <td>{{ $i->qualifica ?? '—' }}</td>
                            <td>{{ $i->disciplina ?? '—' }}</td>
                            <td class="text-end text-nowrap">€ {{ number_format((float) $i->tariffa_oraria, 2, ',', '.') }}</td>
                            <td class="text-center">
                                @if ($i->attivo)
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

        {{ $istruttori->links() }}
    @endif
@endsection
