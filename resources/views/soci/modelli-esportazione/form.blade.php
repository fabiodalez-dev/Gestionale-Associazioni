@extends('layouts.app')

@section('title', $modello->exists ? 'Modifica modello' : 'Nuovo modello di esportazione')

@section('content')
@php
    $etichette = array_merge(...array_values($gruppi));
    $colonne = old('colonne', $modello->colonne);
    $fisso = \App\Services\Soci\CampiEsportazione::FISSO;
@endphp
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('modelli-esportazione.index') }}"><i class="bi bi-arrow-left me-1"></i>Modelli di esportazione</a>
    <h1 class="h2">{{ $modello->exists ? 'Modifica modello' : 'Nuovo modello' }}</h1>
</div>

@if ($errors->any())
    <div class="alert alert-danger" role="alert">@foreach (array_unique($errors->all()) as $errore)<div>{{ $errore }}</div>@endforeach</div>
@endif

<form method="POST" action="{{ $modello->exists ? route('modelli-esportazione.update', $modello) : route('modelli-esportazione.store') }}">
    @csrf
    @if ($modello->exists) @method('PUT') @endif
    <div class="row g-3 mb-3">
        <div class="col-md-6"><label class="form-label" for="nome">Nome</label><input type="text" class="form-control" id="nome" name="nome" maxlength="120" required value="{{ old('nome', $modello->nome) }}" placeholder="Es. Tesseramento per l'ente"></div>
        <div class="col-6 col-md-3"><label class="form-label" for="formato">File</label>
            <select class="form-select" id="formato" name="formato">@foreach (\App\Models\ModelloEsportazione::FORMATI as $valore => $nome)<option value="{{ $valore }}" @selected(old('formato', $modello->formato) === $valore)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-6 col-md-3"><label class="form-label" for="separatore">Separatore (solo CSV)</label>
            <select class="form-select" id="separatore" name="separatore">@foreach (\App\Models\ModelloEsportazione::SEPARATORI as $valore => $nome)<option value="{{ $valore }}" @selected(old('separatore', $modello->separatore) === (string) $valore)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-6 col-md-3"><label class="form-label" for="formato_data">Date</label>
            <select class="form-select" id="formato_data" name="formato_data">@foreach (\App\Models\ModelloEsportazione::FORMATI_DATA as $valore => $esempio)<option value="{{ $valore }}" @selected(old('formato_data', $modello->formato_data) === $valore)>{{ $esempio }}</option>@endforeach</select></div>
        <div class="col-md-9 d-flex flex-wrap align-items-end gap-4">
            <div class="form-check"><input type="checkbox" class="form-check-input" id="con_intestazioni" name="con_intestazioni" value="1" @checked($errors->any() ? old('con_intestazioni') : $modello->con_intestazioni)><label class="form-check-label" for="con_intestazioni">Prima riga con le intestazioni</label></div>
            @can('condividi', \App\Models\ModelloEsportazione::class)
                <div class="form-check"><input type="checkbox" class="form-check-input" id="condiviso" name="condiviso" value="1" @checked($errors->any() ? old('condiviso') : $modello->isCondiviso())><label class="form-check-label" for="condiviso">Condiviso con gli altri operatori</label></div>
            @endcan
        </div>
    </div>

    <h2 class="h5">Colonne</h2>
    <p class="text-muted small">Escono nell'ordine in cui le vedi. Codici, telefoni e date restano testo in Excel. Consegna solo i dati che il destinatario ti chiede.</p>
    <ol class="list-group list-group-numbered mb-3" id="colonne">
        @foreach (is_array($colonne) ? $colonne : [] as $i => $colonna)
            @include('soci.modelli-esportazione._colonna', ['i' => $i, 'campo' => (string) ($colonna['campo'] ?? ''), 'intestazione' => (string) ($colonna['intestazione'] ?? ''), 'valore' => (string) ($colonna['valore'] ?? '')])
        @endforeach
    </ol>
    <template id="modelloColonna">@include('soci.modelli-esportazione._colonna', ['i' => '__N__', 'campo' => '', 'intestazione' => '', 'valore' => ''])</template>

    <div class="row g-2 align-items-end mb-4">
        <div class="col-12 col-sm-8 col-md-6"><label class="form-label" for="nuovoCampo">Campo da aggiungere</label>
            <select class="form-select" id="nuovoCampo">
                @foreach ($gruppi as $gruppo => $campi)
                    <optgroup label="{{ $gruppo }}">@foreach ($campi as $campo => $etichetta)<option value="{{ $campo }}">{{ $etichetta }}</option>@endforeach</optgroup>
                @endforeach
            </select></div>
        <div class="col-12 col-sm-auto"><button type="button" class="btn btn-outline-primary w-100" id="aggiungiColonna"><i class="bi bi-plus-lg me-1"></i>Aggiungi colonna</button></div>
    </div>
    <button type="submit" class="btn btn-primary">Salva il modello</button>
</form>
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    const elenco = document.getElementById('colonne');
    const scelta = document.getElementById('nuovoCampo');
    const modello = document.getElementById('modelloColonna');
    let n = Date.now();

    document.getElementById('aggiungiColonna').addEventListener('click', function () {
        const contenitore = document.createElement('div');
        contenitore.innerHTML = modello.innerHTML.replaceAll('__N__', 'n' + (n++));
        const riga = contenitore.firstElementChild;
        const nome = scelta.options[scelta.selectedIndex].text;
        riga.querySelector('[data-campo]').value = scelta.value;
        riga.querySelector('[data-nome]').textContent = nome;
        riga.querySelector('[data-intestazione]').value = nome;
        const valore = riga.querySelector('[data-valore]');
        valore.classList.toggle('d-none', scelta.value !== @json($fisso));
        elenco.appendChild(riga);
        riga.querySelector('[data-intestazione]').focus();
    });

    elenco.addEventListener('click', function (e) {
        const pulsante = e.target.closest('[data-azione]');
        if (!pulsante) return;
        const riga = pulsante.closest('li');
        if (pulsante.dataset.azione === 'togli') { riga.remove(); return; }
        if (pulsante.dataset.azione === 'su' && riga.previousElementSibling) elenco.insertBefore(riga, riga.previousElementSibling);
        if (pulsante.dataset.azione === 'giu' && riga.nextElementSibling) elenco.insertBefore(riga.nextElementSibling, riga);
        pulsante.focus();
    });
})();
</script>
@endpush
