@extends('layouts.app')

@section('title', 'Visite')

@section('content')
<link rel="stylesheet" href="{{ route('plugin.risorsa', ['nome' => 'registro-visite', 'percorso' => 'visite.css']) }}">
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">{{ $socio ? 'Visite di '.$socio->nome_completo : 'Visite' }}</h1>
    @if ($socio)
        <a href="{{ route('soci.show', $socio) }}" class="btn btn-outline-secondary">Torna alla scheda</a>
    @endif
</div>

@if ($socio)
    <form method="POST" action="{{ route('plugin.registro-visite.segna') }}" class="card card-body mb-4">
        @csrf
        <input type="hidden" name="soci_ids[]" value="{{ $socio->id }}">
        <label class="form-label" for="nota">Nota</label>
        <input type="text" class="form-control mb-2" id="nota" name="nota" maxlength="200" value="{{ old('nota') }}">
        <div><button type="submit" class="btn btn-primary">Segna una visita oggi</button></div>
    </form>
@endif

<ul class="visite">
    @forelse ($visite as $visita)
        <li>
            <strong>{{ $visita->giorno->format('d/m/Y') }}</strong>
            <a href="{{ route('plugin.registro-visite.socio', $visita->socio) }}">{{ $visita->socio->nome_completo }}</a>
            {{ $visita->nota }}
        </li>
    @empty
        <li class="text-muted">Nessuna visita.</li>
    @endforelse
</ul>
{{ $visite->links() }}
@endsection
