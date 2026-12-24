@extends('layouts.app')

@section('title', 'Squadre - '.session('app_name', config('app.name')))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-people me-2"></i>Squadre</h1>
    <p class="text-muted mb-0">Atleti, staff e convocazioni alle gare.</p>
</div>

@can('create', \App\Models\Squadra::class)
    <form method="POST" action="{{ route('squadre.store') }}" class="card mb-3">
        @csrf
        <div class="card-body row g-2 align-items-end">
            <h2 class="h6 mb-0">Nuova squadra</h2>
            @include('asd.squadre._campi', ['squadra' => new \App\Models\Squadra])
            <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">Crea</button></div>
        </div>
    </form>
@endcan

@if ($squadre->isEmpty())
    <p class="text-muted">Nessuna squadra.</p>
@else
    <div class="list-group">
        @foreach ($squadre as $squadra)
            <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2" href="{{ route('squadre.show', $squadra) }}">
                <span>
                    <span class="fw-semibold">{{ $squadra->nome }}</span>
                    @unless ($squadra->attiva)<span class="badge bg-secondary">Non attiva</span>@endunless
                    <span class="d-block small text-muted">{{ implode(' · ', array_filter([$squadra->disciplina, $squadra->categoria])) }}</span>
                </span>
                <span class="small text-muted text-end">{{ $squadra->membri_count }} in squadra<br>{{ $squadra->prossime_count }} {{ $squadra->prossime_count === 1 ? 'gara' : 'gare' }} in arrivo</span>
            </a>
        @endforeach
    </div>
@endif
@endsection
