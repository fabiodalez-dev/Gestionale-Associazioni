@extends('pubblico.layouts.app')

@section('title', __('Diventa volontario').' — '.$associazione->nome)

@section('content')
    <h1 class="h3 mb-2">{{ __('Diventa volontario') }}</h1>
    <p class="text-muted">{{ __('Scegli una posizione e lascia i tuoi recapiti: ti contattiamo noi.') }}</p>
    <div class="row g-3 mb-4">
        @foreach ($posizioni as $posizione)
            <div class="col-md-6"><div class="card h-100"><div class="card-body d-flex flex-column">
                <h2 class="h5">{{ $posizione->nome }}</h2>
                @include('pubblico.volontariato._dettagli')
                <div class="mt-auto"><a href="{{ route('pubblico.volontariato.show', [$associazione->slug, $posizione->id]) }}" class="btn btn-primary" aria-label="{{ __('Candidati: :posizione', ['posizione' => $posizione->nome]) }}">{{ __('Candidati') }}</a></div>
            </div></div></div>
        @endforeach
    </div>
@endsection
