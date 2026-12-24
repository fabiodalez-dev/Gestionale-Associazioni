@extends('layouts.guest')

@section('title', __('Entra con il link'))
@section('brand-icon', 'bi-envelope-check')
@section('heading', $nomeAssociazione ?? __('Entra con il link'))
@section('subheading', $nomeAssociazione ? __('Entra con il link') : '')

@section('content')
    @if ($persona)
        <p>{{ __('Stai entrando come :nome.', ['nome' => trim($persona->nome.' '.$persona->cognome)]) }}</p>
        <form method="POST" action="{{ url()->current() }}">
            @csrf
            <button type="submit" class="btn-login">{{ __('Entra') }}</button>
        </form>
    @else
        <p>{{ __('Il link non è più valido: chiedine un altro.') }}</p>
        <a class="btn-login d-block text-center text-decoration-none" href="{{ $login }}">{{ __('Torna al login') }}</a>
    @endif
@endsection
