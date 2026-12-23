@extends('area-soci.layouts.app')

@section('title', 'Documenti da firmare - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2">Documenti da firmare</h1></div>
    @forelse ($firme as $f)
        <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div><strong>{{ $f->richiesta?->titolo }}</strong><div class="small text-muted">{{ $f->firmato_il ? 'Firmato il '.$f->firmato_il->timezone('Europe/Rome')->format('d/m/Y') : ($f->rifiutato_il ? 'Rifiutato' : 'Entro il '.$f->richiesta?->scade_il->format('d/m/Y')) }}</div></div>
            @if ($f->aperta())<a href="{{ $f->link() }}" class="btn btn-primary">Leggi e firma</a>@endif
        </div></div>
    @empty
        <p class="text-muted">Nessun documento.</p>
    @endforelse
@endsection
