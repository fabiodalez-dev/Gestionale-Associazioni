@extends('pubblico.layouts.app')

@section('title', $modulo->titolo.' — '.$associazione->nome)

@if ($modulo->accesso !== \App\Models\ModuloOnline::PUBBLICO)
    @push('meta')<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">@endpush
@endif

@section('content')
<div class="row justify-content-center"><div class="col-lg-8">
    <h1 class="h3">{{ $modulo->titolo }}</h1>
    @if ($modulo->descrizione)<p>{!! nl2br(e($modulo->descrizione)) !!}</p>@endif
    @if ($sito !== null && session('success'))
        <p><a href="{{ $sito }}" rel="noopener" class="btn btn-primary"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Torna al sito dell\'associazione') }}</a></p>
    @endif
    @if ($soloSoci)
        <div class="alert alert-info">{{ __('Questo modulo è riservato ai soci.') }} <a href="{{ route('pubblico.login', $associazione->slug) }}">{{ __('Accedi') }}</a> {{ __('oppure') }} <a href="{{ route('area-soci.login') }}">{{ __('entra in area soci') }}</a>.</div>
    @elseif ($chiuso !== null)
        <div class="alert alert-info">{{ $chiuso }}</div>
    @elseif ($paginaIntera !== null)
        <p class="text-muted">{{ __('Il modulo si apre in una pagina intera.') }}</p>
        <a href="{{ $paginaIntera }}" target="_top" class="btn btn-primary">{{ __('Apri il modulo') }}</a>
    @else
        {{-- _self: nella pagina incorporata i link aprono quella intera --}}
        <form method="POST" target="_self" action="{{ url()->full() }}" enctype="multipart/form-data">
            @csrf
            <x-honeypot />
            @include('moduli-online._compila', ['firmatario' => $socio?->nome_completo])
        </form>
    @endif
</div></div>
@endsection
