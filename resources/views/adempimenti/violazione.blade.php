@extends('layouts.app')

@section('title', 'Violazione dei dati')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Violazione dei dati</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('privacy-registri.index') }}" class="btn btn-outline-secondary">Torna ai registri</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati della violazione</h2>
    <form method="POST" action="{{ route('privacy-registri.violazioni.update', $violazione) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="v-scoperta_il">Scoperta il *</label><input type="datetime-local" class="form-control" id="v-scoperta_il" name="scoperta_il" value="{{ old('scoperta_il', $violazione?->scoperta_il?->format('Y-m-d\TH:i')) }}" required></div>
            <div class="col-md-6"><label class="form-label" for="v-dati_coinvolti">Dati coinvolti *</label><input type="text" class="form-control" id="v-dati_coinvolti" name="dati_coinvolti" value="{{ old('dati_coinvolti', $violazione?->dati_coinvolti) }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="v-descrizione">Che cosa è successo *</label><textarea class="form-control" id="v-descrizione" name="descrizione" rows="3" required>{{ old('descrizione', $violazione?->descrizione) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-conseguenze">Conseguenze probabili</label><textarea class="form-control" id="v-conseguenze" name="conseguenze" rows="3">{{ old('conseguenze', $violazione?->conseguenze) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-misure">Misure prese</label><textarea class="form-control" id="v-misure" name="misure" rows="3">{{ old('misure', $violazione?->misure) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-motivazione_rischio">Valutazione del rischio</label><textarea class="form-control" id="v-motivazione_rischio" name="motivazione_rischio" rows="3">{{ old('motivazione_rischio', $violazione?->motivazione_rischio) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-rischio">Rischio per le persone</label><select class="form-select" id="v-rischio" name="rischio">@foreach (\App\Models\ViolazioneDati::RISCHI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('rischio', $violazione?->rischio ?? 'probabile') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-6"><label class="form-label" for="v-interessati_numero">Persone coinvolte</label><input type="number" class="form-control" id="v-interessati_numero" name="interessati_numero" value="{{ old('interessati_numero', $violazione?->interessati_numero) }}" min="0"></div>
            <div class="col-md-6"><label class="form-label" for="v-notificata_il">Notificata al Garante il</label><input type="datetime-local" class="form-control" id="v-notificata_il" name="notificata_il" value="{{ old('notificata_il', $violazione?->notificata_il?->format('Y-m-d\TH:i')) }}"></div>
            <div class="col-md-6"><label class="form-label" for="v-interessati_avvisati_il">Interessati avvisati il</label><input type="date" class="form-control" id="v-interessati_avvisati_il" name="interessati_avvisati_il" value="{{ old('interessati_avvisati_il', $violazione?->interessati_avvisati_il?->toDateString()) }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
@endsection
