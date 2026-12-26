@extends('layouts.app')

@section('title', 'Volontario n. '.$volontario->numero)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Volontario n. {{ $volontario->numero }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('registro-volontari.index') }}" class="btn btn-outline-secondary">Torna al registro</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati del registro</h2>
    <form method="POST" action="{{ route('registro-volontari.update', $volontario) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label" for="sezione">Sezione</label><select class="form-select" id="sezione" name="sezione">@foreach (\App\Models\VolontarioRegistro::SEZIONI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('sezione', $volontario?->sezione ?? 'stabile') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-4"><label class="form-label" for="cognome">Cognome</label><input type="text" class="form-control" id="cognome" name="cognome" value="{{ old('cognome', $volontario?->cognome) }}" maxlength="100"></div>
            <div class="col-md-4"><label class="form-label" for="nome">Nome</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $volontario?->nome) }}" maxlength="100"></div>
            <div class="col-md-4"><label class="form-label" for="codice_fiscale">Codice fiscale</label><input type="text" class="form-control" id="codice_fiscale" name="codice_fiscale" value="{{ old('codice_fiscale', $volontario?->codice_fiscale) }}" maxlength="16"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="nato_a">Nato a</label><input type="text" class="form-control" id="nato_a" name="nato_a" value="{{ old('nato_a', $volontario?->nato_a) }}" maxlength="150"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="nato_il">Nato il</label><input type="date" class="form-control" id="nato_il" name="nato_il" value="{{ old('nato_il', $volontario?->nato_il?->toDateString()) }}"></div>
            <div class="col-md-12"><label class="form-label" for="residenza">Residenza o domicilio</label><input type="text" class="form-control" id="residenza" name="residenza" value="{{ old('residenza', $volontario?->residenza) }}" maxlength="255"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="iniziato_il">Inizio attività *</label><input type="date" class="form-control" id="iniziato_il" name="iniziato_il" value="{{ old('iniziato_il', $volontario?->iniziato_il?->toDateString()) }}" required></div>
            <div class="col-6 col-md-4"><label class="form-label" for="cessato_il">Fine attività</label><input type="date" class="form-control" id="cessato_il" name="cessato_il" value="{{ old('cessato_il', $volontario?->cessato_il?->toDateString()) }}"></div>
            <div class="col-md-12"><label class="form-label" for="numero_socio">N. socio</label><input type="text" class="form-control @error('numero_socio') is-invalid @enderror" id="numero_socio" name="numero_socio" value="{{ old('numero_socio', $volontario->socio()->withoutGlobalScopes()->value('numero_socio')) }}" maxlength="50" aria-describedby="aiuto-numero-socio">@error('numero_socio')<div class="invalid-feedback">{{ $message }}</div>@enderror<div class="form-text" id="aiuto-numero-socio">Collega l'iscrizione alla scheda di un socio. I dati del registro non cambiano. Lascia vuoto se non ha una scheda.</div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
@endsection
