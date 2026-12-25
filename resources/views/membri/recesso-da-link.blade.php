@extends('membri.cornice-link')

@section('title', __('Lascio l\'associazione'))

@section('content')
@if ($richiesta->confermata_at)
    <p>{{ __('La richiesta per :nome è alla segreteria.', ['nome' => $nome]) }}</p>
@else
    <p>{{ __('Confermi la richiesta di lasciare l\'associazione per :nome? Arriva alla segreteria, che registra l\'uscita.', ['nome' => $nome]) }}</p>
    <form method="POST" action="{{ $indirizzo }}">
        @csrf
        <button type="submit" class="btn btn-danger">{{ __('Conferma la richiesta') }}</button>
    </form>
@endif
@endsection
