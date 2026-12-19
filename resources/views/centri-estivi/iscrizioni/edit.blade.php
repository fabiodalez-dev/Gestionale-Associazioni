@extends('layouts.app')

@section('title', 'Modifica iscrizione - '.$centro->nome.' - '.session('app_name', config('app.name')))

@php
    /** @var \App\Models\IscrizioneCentroEstivo $iscrizione */
    $quotaPagata = $iscrizione->quota !== null && ($iscrizione->quota->isPagata() || filled($iscrizione->quota->gateway_transaction_id));
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1"><i class="bi bi-pencil me-2"></i>Modifica iscrizione</h1>
            <p class="text-muted mb-0">{{ $iscrizione->socio?->cognome }} {{ $iscrizione->socio?->nome }} · {{ $centro->nome }} {{ $centro->anno }}</p>
        </div>
        <a href="{{ route('centri-estivi.show', $centro) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>{{ $centro->nome }}</a>
    </div>

    @if ($quotaPagata)
        <div class="alert alert-info">
            <i class="bi bi-info-circle me-1"></i>La quota di questa iscrizione è già pagata: puoi cambiare periodi e servizi solo se il totale resta lo stesso. Per un supplemento crea una quota a parte; per un rimborso annulla l'iscrizione e registra il rimborso.
        </div>
    @else
        <div class="alert alert-light border small">
            I periodi e i servizi già scelti tengono il prezzo applicato all'iscrizione; quelli aggiunti prendono il prezzo attuale. La quota da pagare si aggiorna con il nuovo totale.
        </div>
    @endif

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]) }}">
                @csrf
                @method('PUT')
                @include('centri-estivi.iscrizioni._form')
                <div class="text-end mt-3">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva</button>
                </div>
            </form>
        </div>
    </div>
@endsection
