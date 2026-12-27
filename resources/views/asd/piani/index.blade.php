@extends('layouts.app')

@section('title', 'Piani di abbonamento - '.session('app_name', config('app.name')))

@section('content')
@php
    $erroriPiano = old('_form') === 'piano' && $errors->any();
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-tags me-2"></i>Piani di abbonamento</h1>
        <p class="text-muted mb-0">
            Abbonamenti a periodo (mesi o giorni, es. la settimana di un centro estivo) e carnet di ingressi.
            Le quote che generano non sono quote associative: non rinnovano la tessera.
        </p>
    </div>
    @can('create', \App\Models\PianoAbbonamento::class)
        <button type="button" class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#nuovo-piano" aria-expanded="{{ $erroriPiano && ! old('_piano_id') ? 'true' : 'false' }}" aria-controls="nuovo-piano">
            <i class="bi bi-plus-lg me-1"></i>Nuovo piano
        </button>
    @endcan
</div>

@if ($erroriPiano)
    <div class="alert alert-danger py-2" role="alert">
        @foreach ($errors->all() as $messaggio)
            <div>{{ $messaggio }}</div>
        @endforeach
    </div>
@endif

@can('create', \App\Models\PianoAbbonamento::class)
    <div class="collapse {{ $erroriPiano && ! old('_piano_id') ? 'show' : '' }} mb-4" id="nuovo-piano">
        <div class="border rounded p-3">
            @include('asd.piani._form', ['azione' => route('piani-abbonamento.store'), 'metodo' => 'POST', 'piano' => null, 'prefisso' => 'piano-nuovo', 'etichettaInvio' => 'Aggiungi'])
        </div>
    </div>
@endcan

<div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>Piano</th>
                <th>Tipo</th>
                <th>Corso</th>
                <th class="text-end">Prezzo</th>
                <th>Stato</th>
                <th class="text-end">Azioni</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($piani as $piano)
                <tr>
                    <td>
                        <span class="fw-medium">{{ $piano->nome }}</span>
                        <div class="small text-muted">{{ $piano->descrizioneDurata() }}@if ($piano->descrizioneRate() !== '') · {{ $piano->descrizioneRate() }}@endif</div>
                        @if ($piano->numeroRate() > 1 && $piano->rateScelte() !== [])
                            <div class="small text-muted" data-rate-scelte>{{ implode(' · ', array_map(fn (array $r) => $r['scadenza']->format('d/m/Y').': € '.number_format($r['importo'], 2, ',', '.'), $piano->rateScelte())) }}</div>
                        @endif
                    </td>
                    <td>{{ \App\Models\PianoAbbonamento::TIPI[$piano->tipo] ?? $piano->tipo }}</td>
                    <td>
                        @if ($piano->corso_id === null)
                            Tutti i corsi
                        @else
                            {{ $piano->corso?->nome ?? 'Corso eliminato' }}@if ($piano->corso?->trashed()) <span class="text-muted small">(eliminato)</span>@endif
                        @endif
                    </td>
                    <td class="text-end text-nowrap">€ {{ number_format((float) $piano->prezzo, 2, ',', '.') }}</td>
                    <td><span class="badge {{ $piano->attivo ? 'bg-success' : 'bg-secondary' }}">{{ $piano->attivo ? 'Attivo' : 'Non attivo' }}</span></td>
                    <td class="text-end text-nowrap">
                        @can('update', $piano)
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#piano-{{ $piano->id }}" aria-expanded="false" aria-controls="piano-{{ $piano->id }}" title="Modifica" aria-label="Modifica il piano {{ $piano->nome }}"><i class="bi bi-pencil"></i></button>
                        @endcan
                        @can('delete', $piano)
                            <form method="POST" action="{{ route('piani-abbonamento.destroy', $piano) }}" class="d-inline" data-conferma="Eliminare il piano {{ $piano->nome }}?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina il piano {{ $piano->nome }}"><i class="bi bi-trash"></i></button>
                            </form>
                        @endcan
                    </td>
                </tr>
                @can('update', $piano)
                    <tr class="collapse {{ $erroriPiano && old('_piano_id') === $piano->id ? 'show' : '' }}" id="piano-{{ $piano->id }}">
                        <td colspan="6" class="bg-body-tertiary">
                            @include('asd.piani._form', ['azione' => route('piani-abbonamento.update', $piano), 'metodo' => 'PUT', 'piano' => $piano, 'prefisso' => 'piano-'.$piano->id, 'etichettaInvio' => 'Salva'])
                        </td>
                    </tr>
                @endcan
            @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>Nessun piano.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
