@extends('pubblico.layouts.app')

@section('title', __('Corsi — ').$associazione->nome)
@section('canonical', route('pubblico.corsi.index', $associazione->slug))

@section('content')
    <h1 class="h3 mb-4">{{ __('Corsi') }}</h1>
    @if ($corsi->isEmpty() && $mie->isEmpty())<p class="text-muted">{{ __('Al momento non ci sono corsi aperti.') }}</p>@endif
    @include('_corsi-elenco', ['link' => fn ($corso) => route('pubblico.corsi.show', ['associazione' => $associazione->slug, 'corso' => $corso->id] + \App\Support\PaginaIncorporata::versoIntera(request(), $associazione))])
@endsection
