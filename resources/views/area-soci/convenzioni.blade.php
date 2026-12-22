@extends('area-soci.layouts.app')

@section('title', 'Convenzioni - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2">Convenzioni</h1></div>
    @if ($qr)
        <div class="card mb-4"><div class="card-body d-flex flex-wrap align-items-center gap-3">
            <img src="{{ $qr }}" alt="Codice QR della tessera {{ $tessera->numero_tessera }}" width="180" height="180">
            <p class="mb-0">Mostra questo codice a chi ti fa lo sconto: inquadrandolo vede che la tessera è valida.</p>
        </div></div>
    @endif
    @if ($convenzioni->isEmpty())<p class="text-muted">Nessuna convenzione attiva.</p>@else @include('_convenzioni')@endif
@endsection
