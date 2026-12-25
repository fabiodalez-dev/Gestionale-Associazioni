@extends('membri.cornice-link')

@section('title', $versione->titolo)

@section('content')
@if ($socio->isMinorenne()) <p>{{ __('Per :nome', ['nome' => $socio->nome_completo]) }}</p> @endif
@include('membri._testo', ['azione' => $indirizzo])
@endsection
