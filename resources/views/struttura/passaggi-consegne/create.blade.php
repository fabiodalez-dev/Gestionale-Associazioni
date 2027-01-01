@extends('layouts.app')

@section('title', 'Nuovo passaggio di consegne')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Nuovo passaggio di consegne</h1>
    <a href="{{ route('passaggi-consegne.index') }}" class="btn btn-outline-secondary">Torna ai passaggi</a>
</div>
<form method="POST" action="{{ route('passaggi-consegne.store') }}" class="card"><div class="card-body">
    @csrf
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label" for="carica_id">Chi lascia</label>
            <select class="form-select @error('carica_id') is-invalid @enderror" id="carica_id" name="carica_id">
                <option value="">Non è negli organi sociali</option>
                @foreach ($cariche as $c)
                    <option value="{{ $c->id }}" @selected(old('carica_id', $carica?->id) === $c->id)>{{ $c->ruolo }}: {{ $c->socio?->nome_completo }}{{ $c->fine ? ' (fino al '.$c->fine->format('d/m/Y').')' : '' }}</option>
                @endforeach
            </select>
            @error('carica_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">Dalla scheda del socio arrivano prestiti, materiale da rendere e verbali da firmare.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="utente_id">Il suo utente nel gestionale</label>
            <select class="form-select @error('utente_id') is-invalid @enderror" id="utente_id" name="utente_id">
                <option value="">Non ne ha uno</option>
                @foreach ($staff as $u)
                    <option value="{{ $u->id }}" @selected(old('utente_id', $proposto?->id) === $u->id)>{{ $u->nome_completo }} ({{ $u->email }})</option>
                @endforeach
            </select>
            @error('utente_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">{{ $proposto ? 'Proposto perché ha la stessa email del socio: controlla che sia giusto.' : 'Dall\'utente arrivano accesso, scadenze, attività, progetti e richieste.' }}</div>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="data">Data del passaggio</label>
            <input type="date" class="form-control @error('data') is-invalid @enderror" id="data" name="data" value="{{ old('data', ($carica?->fine ?? \App\Support\OraItaliana::giorno())->format('Y-m-d')) }}" required>
            @error('data')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    </div>
    <fieldset class="my-4">
        <legend class="h6">Da ricordare anche</legend>
        @foreach (\App\Services\Struttura\PassaggioDiConsegne::PROMEMORIA as $chiave => $testo)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="promemoria-{{ $chiave }}" name="promemoria[]" value="{{ $chiave }}" @checked(old('data') === null ? $conPromemoria : in_array($chiave, (array) old('promemoria', []), true))>
                <label class="form-check-label" for="promemoria-{{ $chiave }}">{{ $testo }}</label>
            </div>
        @endforeach
    </fieldset>
    <div class="mb-3">
        <label class="form-label" for="note">Note per il verbale (facoltative)</label>
        <textarea class="form-control @error('note') is-invalid @enderror" id="note" name="note" rows="3" maxlength="2000">{{ old('note') }}</textarea>
        @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <button type="submit" class="btn btn-primary">Prepara la lista</button>
    <span class="form-text ms-2">Non cambia ancora niente: né accessi né incarichi.</span>
</div></form>
@endsection
