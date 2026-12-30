@extends('pubblico.layouts.app')

@section('title', $corso->nome.' — '.$associazione->nome)
@section('canonical', route('pubblico.corsi.show', [$associazione->slug, $corso->id]))

@section('content')
    <a class="small" href="{{ route('pubblico.corsi.index', $associazione->slug) }}"><i class="bi bi-arrow-left me-1"></i>{{ __('Corsi') }}</a>
    <h1 class="h3 mb-3">{{ $corso->nome }}</h1>
    @include('_corso-scheda', ['azione' => route('pubblico.corsi.iscrivi', [$associazione->slug, $corso->id])])
    @if ($aperte && $persone === [])
        <div class="card"><div class="card-body">
            @if ($account === null)
                <p>{{ __('Per iscriverti entra con il tuo account di socio.') }}</p>
                <a class="btn btn-primary" href="{{ route('pubblico.login', $associazione->slug) }}">{{ __('Accedi') }}</a>
            @else
                <p>{{ __('I corsi sono per i soci. Prima chiedi l\'iscrizione all\'associazione.') }}</p>
            @endif
            <a class="btn btn-outline-primary" href="{{ route('pubblico.iscriviti', $associazione->slug) }}">{{ __('Diventa socio') }}</a>
        </div></div>
    @endif
    @if ($sito !== null)<div class="mt-4">@include('pubblico._torna-al-sito', ['classe' => 'btn-outline-secondary'])</div>@endif
@endsection
