@extends('area-soci.layouts.app')

@section('title', $corso->nome.' - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.corsi') }}"><i class="bi bi-arrow-left me-1"></i>Corsi</a>
        <h1 class="h2">{{ $corso->nome }}</h1>
    </div>
    @include('_corso-scheda', ['azione' => route('area-soci.corsi.iscrivi', $corso->id)])
@endsection
