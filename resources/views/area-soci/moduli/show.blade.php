@extends('area-soci.layouts.app')

@section('title', $modulo->titolo.' - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><a class="small" href="{{ route('area-soci.moduli') }}">Moduli</a><h1 class="h2">{{ $modulo->titolo }}</h1></div>
    @if ($modulo->descrizione)<p>{!! nl2br(e($modulo->descrizione)) !!}</p>@endif
    @if ($chiuso !== null)
        <div class="alert alert-info">{{ $chiuso }}</div>
    @else
        <form method="POST" action="{{ route('area-soci.moduli.store', $modulo) }}" enctype="multipart/form-data">
            @csrf
            @include('moduli-online._compila', ['firmatario' => $socio->nome_completo])
        </form>
    @endif
@endsection
