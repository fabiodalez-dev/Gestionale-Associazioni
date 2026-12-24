@extends('layouts.app')

@section('title', 'Esporta tutti i dati')

@php($attiva = $utente->two_factor_secret !== null && $utente->two_factor_confirmed_at !== null)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Esporta tutti i dati</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('configurazioni.index') }}" class="btn btn-outline-secondary">Torna alle configurazioni</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuovo archivio</h2>
    <p>Uno ZIP con tutte le tabelle dell'associazione, in CSV e JSON, e i file caricati. Serve per cambiare gestore, passare a un'installazione propria o conservare una copia a fine mandato.</p>
    <p class="text-muted">Contiene i dati personali di tutti: tienilo cifrato e cancellalo quando non serve più. Password, chiavi dei servizi esterni e segnalazioni safeguarding restano fuori. Gli altri amministratori ricevono un avviso.</p>
    @if ($omesse !== [])
        <div class="alert alert-info">Non hai il permesso di leggere alcune schede riservate (infortuni, minori, controlli o beneficiari), quindi non saranno nell'archivio.</div>
    @endif
    @if ($attiva)
        <form method="POST" action="{{ route('esportazione.store') }}">
            @csrf
            @include('struttura.esportazione._conferma', ['id' => 'nuovo'])
            <button type="submit" class="btn btn-primary mt-3">Prepara l'archivio</button>
        </form>
    @else
        <div class="alert alert-warning mb-0">Per chiedere l'archivio serve la verifica in due passaggi: <a href="{{ route('profile.show') }}">attivala dal tuo profilo</a>.</div>
    @endif
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Archivi chiesti</h2>
    @forelse ($esportazioni as $e)
        <div class="border-bottom py-3">
            <div><strong>{{ $e->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</strong>, {{ $e->richiesta_da }}: {{ \App\Models\Esportazione::STATI[$e->stato] ?? $e->stato }} @if ($e->scaricabile()) fino al {{ $e->scade_il->timezone('Europe/Rome')->format('d/m/Y H:i') }} @endif</div>
            @if ($e->scaricabile() && $e->utente_id === $utente->id && $attiva)
                <form method="POST" action="{{ route('esportazione.scarica', $e) }}" class="mt-2">
                    @csrf
                    @include('struttura.esportazione._conferma', ['id' => $e->id])
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        @foreach ($e->parti ?? [] as $i => $parte)
                            <button type="submit" name="parte" value="{{ $i + 1 }}" class="btn btn-outline-primary">Scarica {{ count($e->parti) > 1 ? 'la parte '.($i + 1) : '' }} ({{ \Illuminate\Support\Number::fileSize($parte['byte']) }})</button>
                        @endforeach
                    </div>
                </form>
            @endif
        </div>
    @empty
        <p class="text-muted mb-0">Nessuno.</p>
    @endforelse
</div></div>
@endsection
