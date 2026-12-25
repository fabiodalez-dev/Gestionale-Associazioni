@extends('area-soci.layouts.app')

@section('title', 'Attestati - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2">Attestati di partecipazione</h1></div>
    @forelse ($attestati as $attestato)
        <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div><strong>{{ $attestato->titolo }}</strong><div class="small text-muted">{{ ucfirst($attestato->periodo()) }}</div></div>
            <a href="{{ route('area-soci.attestati.pdf', $attestato->id) }}" class="btn btn-primary"><i class="bi bi-download me-1"></i>Scarica il PDF</a>
        </div></div>
    @empty
        <p class="text-muted">Nessun attestato.</p>
    @endforelse
@endsection
