@extends('layouts.app')

@section('title', $chiamata->azione_nome)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2 mb-0">{{ $chiamata->azione_nome }}</h1></div>
<div class="card mb-4"><div class="card-body">
    @if ($chiamata->stato === 'riuscita')
        <p><i class="bi bi-check-circle text-success me-1"></i>Il programma esterno ha ricevuto la richiesta{{ $chiamata->numero_soci > 0 ? ' per '.$chiamata->numero_soci.' '.($chiamata->numero_soci === 1 ? 'socio' : 'soci') : '' }}.</p>
    @elseif ($chiamata->stato === 'fallita')
        <p><i class="bi bi-x-circle text-danger me-1"></i>La richiesta non è riuscita. {{ $chiamata->errore }}</p>
    @else
        <p><i class="bi bi-hourglass-split me-1"></i>La richiesta è ancora in corso.</p>
    @endif
    @if ($esito['messaggio'])
        <p class="text-muted mb-1">Risposta del programma:</p>
        <blockquote class="border-start ps-3 text-break">{!! nl2br(e($esito['messaggio'])) !!}</blockquote>
    @endif
    @if ($esito['avviso'])
        <p class="text-muted">{{ $esito['avviso'] }}</p>
    @endif
    <div class="d-flex flex-wrap gap-2">
        @if ($esito['link'])
            <a href="{{ $esito['link'] }}" class="btn btn-primary" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1"></i>Apri {{ parse_url($esito['link'], PHP_URL_HOST) }}</a>
        @endif
        <a href="{{ $esito['ritorno'] }}" class="btn btn-outline-secondary">Torna al gestionale</a>
    </div>
</div></div>
@endsection
