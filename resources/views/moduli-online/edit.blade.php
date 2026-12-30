@extends('layouts.app')

@section('title', ($modulo->exists ? $modulo->titolo : 'Nuovo modulo').' - '.session('app_name', config('app.name')))

@section('content')
@php
    // Le domande scritte più alcune vuote da riempire
    $campi = array_values(array_filter((array) old('campi', $modulo->campi ?? []), 'is_array'));
    $campi = [...$campi, ...array_fill(0, max(0, min($campi === [] ? 6 : 3, \App\Models\ModuloOnline::MASSIMO_CAMPI - count($campi))), [])];
@endphp
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ $modulo->exists ? route('moduli-online.show', $modulo) : route('moduli-online.index') }}"><i class="bi bi-arrow-left me-1"></i>{{ $modulo->exists ? $modulo->titolo : 'Moduli online' }}</a>
    <h1 class="h2">{{ $modulo->exists ? 'Modifica il modulo' : 'Nuovo modulo' }}</h1>
</div>
<form method="POST" action="{{ $modulo->exists ? route('moduli-online.update', $modulo) : route('moduli-online.store') }}">
    @csrf
    @if ($modulo->exists) @method('PUT') @endif
    <div class="card mb-3"><div class="card-body row g-3">
        <div class="col-md-8"><label class="form-label" for="titolo">Titolo</label><input type="text" class="form-control" id="titolo" name="titolo" value="{{ old('titolo', $modulo->titolo) }}" maxlength="150" required></div>
        <div class="col-md-4"><label class="form-label" for="accesso">Chi può compilarlo</label><select class="form-select" id="accesso" name="accesso">@foreach (\App\Models\ModuloOnline::ACCESSI as $codice => $nome)<option value="{{ $codice }}" @selected(old('accesso', $modulo->accesso) === $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-12"><label class="form-label" for="descrizione">Spiegazione</label><textarea class="form-control" id="descrizione" name="descrizione" rows="3" maxlength="5000">{{ old('descrizione', $modulo->descrizione) }}</textarea></div>
        <div class="col-md-4"><label class="form-label" for="aperto_dal">Apre il</label><input type="datetime-local" class="form-control" id="aperto_dal" name="aperto_dal" value="{{ old('aperto_dal', $modulo->aperto_dal?->format('Y-m-d\TH:i')) }}"></div>
        <div class="col-md-4"><label class="form-label" for="aperto_al">Chiude il</label><input type="datetime-local" class="form-control" id="aperto_al" name="aperto_al" value="{{ old('aperto_al', $modulo->aperto_al?->format('Y-m-d\TH:i')) }}"></div>
        <div class="col-md-4"><label class="form-label" for="limite">Massimo di risposte</label><input type="number" class="form-control" id="limite" name="limite" value="{{ old('limite', $modulo->limite) }}" min="1"></div>
        <div class="col-12">
            @foreach (['pubblicato' => 'Pubblicato', 'una_per_socio' => 'Ogni socio riconosciuto può rispondere una volta sola', 'crea_attivita' => 'Quando arrivano risposte crea un\'attività per la segreteria',
                'senza_socio' => 'Non collegare le risposte ai soci: chi è entrato non risulta, e chi compila lo legge nella pagina', 'istruttoria' => 'Segui ogni risposta: stato, nota interna, progetto e protocollo'] as $campo => $testo)
                <div class="form-check"><input type="hidden" name="{{ $campo }}" value="0"><input type="checkbox" class="form-check-input" id="{{ $campo }}" name="{{ $campo }}" value="1" @checked(old($campo, $modulo->{$campo}))><label class="form-check-label" for="{{ $campo }}">{{ $testo }}</label></div>
            @endforeach
            @error('senza_socio')<div class="text-danger small">{{ $message }}</div>@enderror
            <div class="form-text">Per raccogliere segnalazioni sul territorio usa la domanda «Punto sulla mappa»: accanto c'è un pulsante per la posizione attuale. Le risposte già arrivate restano collegate come sono.</div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h5">Domande</h2>
        <p class="small text-muted">Quando salvi compaiono altre righe vuote. Per togliere una domanda svuota il testo: le risposte già arrivate restano. Non chiedere dati sulla salute.</p>
        @error('campi')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
        @foreach ($campi as $i => $campo)
            @php $opzioni = $campo['opzioni'] ?? ''; @endphp
            <fieldset class="border rounded p-2 mb-2">
                <legend class="visually-hidden">Domanda {{ $i + 1 }}</legend>
                <input type="hidden" name="campi[{{ $i }}][id]" value="{{ $campo['id'] ?? '' }}">
                <div class="row g-2">
                    <div class="col-3 col-md-1"><input type="number" class="form-control form-control-sm" name="campi[{{ $i }}][ordine]" value="{{ $campo['ordine'] ?? $i + 1 }}" aria-label="Ordine della domanda {{ $i + 1 }}"></div>
                    <div class="col-9 col-md-7"><input type="text" class="form-control form-control-sm @error("campi.$i.etichetta") is-invalid @enderror" name="campi[{{ $i }}][etichetta]" value="{{ $campo['etichetta'] ?? '' }}" maxlength="255" placeholder="Domanda" aria-label="Testo della domanda {{ $i + 1 }}"></div>
                    <div class="col-7 col-md-2"><select class="form-select form-select-sm" name="campi[{{ $i }}][tipo]" aria-label="Tipo della domanda {{ $i + 1 }}">@foreach (\App\Models\ModuloOnline::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected(($campo['tipo'] ?? 'text') === $codice)>{{ $nome }}</option>@endforeach</select></div>
                    <div class="col-5 col-md-2"><div class="form-check mt-1"><input type="checkbox" class="form-check-input" id="obbligatorio_{{ $i }}" name="campi[{{ $i }}][obbligatorio]" value="1" @checked($campo['obbligatorio'] ?? false)><label class="form-check-label small" for="obbligatorio_{{ $i }}">Obbligatoria</label></div></div>
                    <div class="col-md-6"><textarea class="form-control form-control-sm @error("campi.$i.opzioni") is-invalid @enderror" name="campi[{{ $i }}][opzioni]" rows="1" placeholder="Scelte dell'elenco, una per riga" aria-label="Scelte della domanda {{ $i + 1 }}">{{ is_array($opzioni) ? implode("\n", $opzioni) : $opzioni }}</textarea>@error("campi.$i.opzioni")<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><input type="text" class="form-control form-control-sm" name="campi[{{ $i }}][aiuto]" value="{{ $campo['aiuto'] ?? '' }}" maxlength="255" placeholder="Spiegazione sotto la domanda" aria-label="Spiegazione della domanda {{ $i + 1 }}"></div>
                </div>
            </fieldset>
        @endforeach
    </div></div>

    <div class="card mb-3"><div class="card-body row g-3">
        <h2 class="h5 mb-0">Dati personali</h2>
        <div class="col-12"><label class="form-label" for="informativa">Perché chiedi questi dati e chi li legge</label><textarea class="form-control" id="informativa" name="informativa" rows="3" maxlength="5000" required aria-describedby="informativa-aiuto">{{ old('informativa', $modulo->informativa) }}</textarea><div class="form-text" id="informativa-aiuto">Chi compila lo legge e lo accetta prima di inviare. Con ogni risposta resta il testo accettato.</div></div>
        <div class="col-md-4"><label class="form-label" for="giorni_conservazione">Cancella ogni risposta dopo (giorni)</label><input type="number" class="form-control" id="giorni_conservazione" name="giorni_conservazione" value="{{ old('giorni_conservazione', $modulo->giorni_conservazione) }}" min="1" max="3650" required></div>
    </div></div>
    <button type="submit" class="btn btn-primary mb-4">Salva</button>
</form>
@endsection
