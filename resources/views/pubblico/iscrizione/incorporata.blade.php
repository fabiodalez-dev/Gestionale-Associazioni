@extends('pubblico.layouts.app')

@section('title', __('Iscriviti — ').$associazione->nome)

@section('content')
    <div class="card"><div class="card-body p-4 text-center">
        <h1 class="h4">{{ __('Iscriviti a :nome', ['nome' => $associazione->nome]) }}</h1>
        <p class="text-muted">{{ __('Il modulo si apre in una pagina intera.') }}</p>
        <a href="{{ $modulo }}" target="_top" class="btn btn-primary">{{ __('Apri il modulo di iscrizione') }}</a>
    </div></div>
@endsection
