@extends('layouts.app')

@section('title', $convocazione->titolo.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('squadre.show', $squadra) }}"><i class="bi bi-arrow-left me-1"></i>{{ $squadra->nome }}</a>
        <h1 class="h2">{{ $convocazione->titolo }}</h1>
    </div>
    @include('asd.squadre._gara', ['rotte' => 'convocazioni.'])
@endsection
