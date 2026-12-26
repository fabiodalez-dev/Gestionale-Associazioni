@extends('layouts.app')

@section('title', 'Mezzi - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-truck me-2"></i>Mezzi</h1>
            <p class="text-muted mb-0">Chi guida, da quando e con quanti chilometri</p>
        </div>
        <a href="{{ route('attrezzature.index') }}" class="btn btn-outline-secondary"><i class="bi bi-box-seam me-1"></i>Inventario</a>
    </div>

    @if ($mezzi->isEmpty())
        <div class="alert alert-info">Nessun mezzo. Apri la scheda di un bene nell'<a href="{{ route('attrezzature.index') }}">inventario</a> e in «Mezzo» indica targa e chilometri.</div>
    @endif

    <div class="row g-3">
        @foreach ($mezzi as $m)
            <div class="col-md-6 col-xl-4">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column gap-2">
                        <div>
                            <h2 class="h5 mb-1">{{ $m->nome }}</h2>
                            <div class="text-muted">{{ $m->targa ?: 'Senza targa' }} · {{ $m->chilometri === null ? 'chilometri non scritti' : number_format($m->chilometri, 0, ',', '.').' km' }}</div>
                        </div>
                        <div>
                            @if ($m->viaggioAperto !== null)
                                <span class="badge bg-primary">In viaggio</span>
                                {{ $m->viaggioAperto->nomeAutista() }}, dal {{ $m->viaggioAperto->partito_il->format('d/m/Y H:i') }}
                            @endif
                            @if ($m->fermo())
                                <span class="badge bg-danger">Fermo</span>
                            @elseif ($m->in_prestito)
                                <span class="badge bg-warning">In prestito</span>
                            @elseif ($m->viaggioAperto === null)
                                <span class="badge bg-success">Libero</span>
                            @endif
                        </div>
                        <a href="{{ route('mezzi.show', $m) }}" class="btn btn-outline-primary mt-auto">Foglio di viaggio<span class="visually-hidden"> di {{ $m->nome }}</span></a>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
    <div class="mt-3">{{ $mezzi->links() }}</div>
@endsection
