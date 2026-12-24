@extends('pubblico.layouts.app')

@section('title', __('Convocazioni di :nome', ['nome' => $socio->nome_completo]))

@section('content')
    <h1 class="h3 mb-4">{{ __('Convocazioni di :nome', ['nome' => $socio->nome_completo]) }}</h1>
    @include('pubblico.account._nav')
    @include('pubblico.account._tutela-nav')
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @forelse ($convocati as $convocato)
        @include('area-soci.squadre._risposta', ['azione' => route('pubblico.account.tutele.convocazioni.rispondi', [$associazione->slug, $tutela, $convocato->id])])
    @empty
        <p>{{ __('Nessuna convocazione.') }}</p>
    @endforelse
@endsection
