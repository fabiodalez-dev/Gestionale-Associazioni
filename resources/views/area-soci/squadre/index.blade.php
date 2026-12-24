@extends('area-soci.layouts.app')

@section('title', 'Convocazioni - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-trophy me-2"></i>Convocazioni</h1>
    </div>
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if ($squadre->isNotEmpty())
        <h2 class="h5">Le squadre che segui</h2>
        <div class="list-group mb-4">
            @foreach ($squadre as $squadra)
                <a class="list-group-item list-group-item-action" href="{{ route('area-soci.squadre.show', $squadra) }}">{{ $squadra->nome }}</a>
            @endforeach
        </div>
        <h2 class="h5">Le tue convocazioni</h2>
    @endif
    @unless ($puoRispondere)<p class="text-muted">Alle convocazioni risponde chi ti fa da tutore, dal suo account.</p>@endunless
    @forelse ($convocati as $convocato)
        @include('area-soci.squadre._risposta', ['azione' => $puoRispondere ? route('area-soci.squadre.rispondi', $convocato->id) : null])
    @empty
        <p class="text-muted">Nessuna convocazione.</p>
    @endforelse
@endsection
