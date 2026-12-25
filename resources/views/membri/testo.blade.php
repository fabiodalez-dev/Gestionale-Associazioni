@extends('membri.pagina')

@section('title', $versione->titolo)

@section('pagina')
@include('membri._testo', ['azione' => $puoConfermare ? $pagina->rotta('testi.conferma', $versione->id) : null])
<a href="{{ $pagina->rotta('documenti') }}" class="btn btn-outline-secondary">{{ __('Torna ai documenti') }}</a>
@endsection
