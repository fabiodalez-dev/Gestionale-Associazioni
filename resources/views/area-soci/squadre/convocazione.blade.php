@extends('area-soci.layouts.app')

@section('title', $convocazione->titolo.' - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.squadre.show', $squadra) }}"><i class="bi bi-arrow-left me-1"></i>{{ $squadra->nome }}</a>
        <h1 class="h2">{{ $convocazione->titolo }}</h1>
    </div>
    @include('asd.squadre._gara', ['rotte' => 'area-soci.convocazioni.'])
@endsection
