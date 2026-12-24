@extends('pubblico.layouts.app')

@section('title', __('Corsi — ').$associazione->nome)
@section('canonical', route('pubblico.corsi.index', $associazione->slug))

@section('content')
    <h1 class="h3 mb-4">{{ __('Corsi') }}</h1>
    @include('_corsi-elenco', ['link' => fn ($corso) => route('pubblico.corsi.show', [$associazione->slug, $corso->id])])
@endsection
