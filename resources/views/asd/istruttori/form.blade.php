@extends('layouts.app')

@section('title', \App\Support\ParolaDocente::in($istruttore->exists ? 'Modifica istruttore' : 'Nuovo istruttore').' - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <h1 class="h2"><i class="bi bi-person-video3 me-2"></i>{{ \App\Support\ParolaDocente::in($istruttore->exists ? 'Modifica istruttore' : 'Nuovo istruttore') }}</h1>
    <a href="{{ $istruttore->exists ? route('istruttori.show', $istruttore) : route('istruttori.index') }}" class="btn btn-outline-secondary">Annulla</a>
</div>

<form method="POST" action="{{ $istruttore->exists ? route('istruttori.update', $istruttore) : route('istruttori.store') }}" class="row g-3" style="max-width: 60rem">
    @csrf
    @if ($istruttore->exists)
        @method('PUT')
    @endif
    <div class="col-md-6">
        <label class="form-label" for="istruttore-cognome">Cognome</label>
        <input type="text" class="form-control @error('cognome') is-invalid @enderror" id="istruttore-cognome" name="cognome" maxlength="100" required value="{{ old('cognome', $istruttore->cognome) }}">
        @error('cognome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-nome">Nome</label>
        <input type="text" class="form-control @error('nome') is-invalid @enderror" id="istruttore-nome" name="nome" maxlength="100" required value="{{ old('nome', $istruttore->nome) }}">
        @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-socio">Socio collegato</label>
        <select class="form-select @error('socio_id') is-invalid @enderror" id="istruttore-socio" name="socio_id">
            <option value="">{{ \App\Support\ParolaDocente::in('Nessuno (istruttore esterno)') }}</option>
            @foreach ($soci as $socio)
                <option value="{{ $socio->id }}" @selected(old('socio_id', $istruttore->socio_id) === $socio->id)>{{ $socio->cognome }} {{ $socio->nome }} (n. {{ $socio->numero_socio }})</option>
            @endforeach
        </select>
        @error('socio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-cf">Codice fiscale</label>
        <input type="text" class="form-control text-uppercase @error('codice_fiscale') is-invalid @enderror" id="istruttore-cf" name="codice_fiscale" maxlength="16" autocomplete="off" value="{{ old('codice_fiscale', $istruttore->codice_fiscale) }}">
        @error('codice_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-email">Email</label>
        <input type="email" class="form-control @error('email') is-invalid @enderror" id="istruttore-email" name="email" maxlength="255" value="{{ old('email', $istruttore->email) }}">
        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-telefono">Telefono</label>
        <input type="tel" class="form-control @error('telefono') is-invalid @enderror" id="istruttore-telefono" name="telefono" maxlength="30" value="{{ old('telefono', $istruttore->telefono) }}">
        @error('telefono')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-qualifica">Qualifica</label>
        <input type="text" class="form-control @error('qualifica') is-invalid @enderror" id="istruttore-qualifica" name="qualifica" maxlength="150" placeholder="Es. Istruttore di 1° livello FIPAV" value="{{ old('qualifica', $istruttore->qualifica) }}">
        @error('qualifica')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="istruttore-rapporto">Tipo di rapporto</label>
        <select class="form-select @error('tipo_rapporto') is-invalid @enderror" id="istruttore-rapporto" name="tipo_rapporto">
            @foreach (\App\Models\Istruttore::TIPI_RAPPORTO as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('tipo_rapporto', $istruttore->tipo_rapporto) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('tipo_rapporto')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Solo un promemoria: inquadramento e adempimenti vanno verificati con il consulente.</div>
    </div>

    <div class="col-12"><h2 class="h6 mt-2 mb-0">Compenso</h2></div>
    <div class="col-md-4">
        <label class="form-label" for="istruttore-compenso">Tipo di compenso</label>
        <select class="form-select @error('tipo_compenso') is-invalid @enderror" id="istruttore-compenso" name="tipo_compenso">
            @foreach (\App\Models\Istruttore::TIPI_COMPENSO as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('tipo_compenso', $istruttore->tipo_compenso) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('tipo_compenso')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="istruttore-tariffa">Tariffa (€)</label>
        <input type="number" class="form-control @error('tariffa_oraria') is-invalid @enderror" id="istruttore-tariffa" name="tariffa_oraria" min="0" step="0.01" inputmode="decimal" value="{{ old('tariffa_oraria', $istruttore->tariffa_oraria) }}">
        @error('tariffa_oraria')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Per ora con il compenso a ore, per lezione con il compenso fisso.</div>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="istruttore-percentuale">Percentuale (%)</label>
        <input type="number" class="form-control @error('percentuale') is-invalid @enderror" id="istruttore-percentuale" name="percentuale" min="0" max="100" step="0.01" inputmode="decimal" value="{{ old('percentuale', $istruttore->percentuale) }}">
        @error('percentuale')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Sulle quote pagate dei suoi corsi (corso, centro estivo e carnet del corso) nel periodo liquidato.</div>
    </div>
    <div class="col-12">
        <div class="form-text mt-0">{{ \App\Support\ParolaDocente::in('Ogni corso assegnato può avere tariffa e percentuale proprie, dalla scheda dell\'istruttore.') }}</div>
    </div>

    <div class="col-12">
        <label class="form-label" for="istruttore-note">Note</label>
        <textarea class="form-control @error('note') is-invalid @enderror" id="istruttore-note" name="note" rows="3" maxlength="5000">{{ old('note', $istruttore->note) }}</textarea>
        @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12">
        <div class="form-check form-switch">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="istruttore-attivo" name="attivo" value="1" @checked(old('attivo', $istruttore->attivo ?? true))>
            <label class="form-check-label" for="istruttore-attivo">Attivo</label>
        </div>
    </div>
    <div class="col-12">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva</button>
    </div>
</form>
@endsection
