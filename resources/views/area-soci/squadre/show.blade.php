@extends('area-soci.layouts.app')

@section('title', $squadra->nome.' - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.squadre') }}"><i class="bi bi-arrow-left me-1"></i>Convocazioni</a>
        <h1 class="h2">{{ $squadra->nome }}</h1>
    </div>
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @include('asd.squadre._gare', ['rotta' => 'area-soci.convocazioni.show'])
    <h2 class="h5 mt-4">Nuova convocazione</h2>
    @if ($atleti->isEmpty())
        <p class="text-muted">La squadra non ha ancora atleti: li aggiunge la segreteria.</p>
    @else
        @include('asd.squadre._modulo', ['azione' => route('area-soci.squadre.store', $squadra), 'convocazione' => null, 'gia' => []])
    @endif
@endsection
