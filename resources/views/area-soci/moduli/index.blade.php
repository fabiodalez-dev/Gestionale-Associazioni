@extends('area-soci.layouts.app')

@section('title', 'Moduli - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2">Moduli</h1></div>
    @if ($moduli->isEmpty())
        <p class="text-muted">Nessun modulo da compilare.</p>
    @else
        <div class="list-group">
            @foreach ($moduli as $modulo)
                <a class="list-group-item list-group-item-action" href="{{ route('area-soci.moduli.show', $modulo) }}">{{ $modulo->titolo }}@if ($modulo->aperto_al)<div class="small text-muted">Fino al {{ $modulo->aperto_al->format('d/m/Y H:i') }}</div>@endif</a>
            @endforeach
        </div>
    @endif
@endsection
