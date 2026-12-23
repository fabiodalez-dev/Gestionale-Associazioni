@extends('layouts.app')

@section('title', $fattura->exists ? 'Modifica fattura' : 'Nuova fattura')

@php
    use App\Models\FatturaEmessa;
    use App\Settings\AsdFiscoSettings;
    $v = fn (string $campo) => old($campo, $fattura->{$campo});
    $righe = array_values(old('righe', $fattura->righe ?? []));
    $righe = $righe === [] ? [['descrizione' => '', 'quantita' => 1, 'prezzo' => '']] : $righe;
@endphp

@section('content')
<h1 class="h2 pt-3 pb-2 mb-3 border-bottom">{{ $fattura->exists ? 'Modifica '.$fattura->etichetta() : 'Nuova fattura' }}</h1>

@if ($clienti->isEmpty())
    <div class="alert alert-info">Prima aggiungi il cliente nei <a href="{{ route('contatti-esterni.index') }}">contatti esterni</a>, con i dati per le fatture.</div>
@endif

<form method="POST" action="{{ $fattura->exists ? route('fatture.update', $fattura) : route('fatture.store') }}">
    @csrf
    @if ($fattura->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-md-3">
            <label class="form-label" for="tipo">Documento *</label>
            <select class="form-select" id="tipo" name="tipo">
                @foreach (FatturaEmessa::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected($v('tipo') === $codice)>{{ $nome }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-5">
            <label class="form-label" for="contatto_esterno_id">Cliente *</label>
            <select class="form-select" id="contatto_esterno_id" name="contatto_esterno_id" required>
                <option value="">Scegli</option>
                @foreach ($clienti as $cliente)<option value="{{ $cliente->id }}" @selected($v('contatto_esterno_id') === $cliente->id)>{{ $cliente->nome }}</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label" for="data">Data *</label>
            <input type="date" class="form-control" id="data" name="data" required value="{{ old('data', $fattura->data?->toDateString()) }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label" for="scadenza">Scadenza</label>
            <input type="date" class="form-control" id="scadenza" name="scadenza" value="{{ old('scadenza', $fattura->scadenza?->toDateString()) }}">
        </div>
        <div class="col-md-5" data-solo-nota>
            <label class="form-label" for="fattura_collegata_id">Fattura da rettificare</label>
            <select class="form-select" id="fattura_collegata_id" name="fattura_collegata_id">
                <option value="">Nessuna</option>
                @foreach ($emesse as $emessa)<option value="{{ $emessa->id }}" @selected($v('fattura_collegata_id') === $emessa->id)>{{ $emessa->numeroCompleto() }}, {{ $emessa->cliente['nome'] ?? '' }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-7">
            <label class="form-label" for="causale">Causale</label>
            <input type="text" class="form-control" id="causale" name="causale" maxlength="200" value="{{ $v('causale') }}">
        </div>
    </div>

    <h2 class="h5 mt-4">Righe</h2>
    <div id="righe">
        @foreach ($righe as $i => $riga)
            <div class="row g-2 mb-2" data-riga>
                <div class="col-12 col-md-7"><input type="text" class="form-control" name="righe[{{ $i }}][descrizione]" maxlength="1000" placeholder="Descrizione" aria-label="Descrizione" value="{{ $riga['descrizione'] ?? '' }}"></div>
                <div class="col-4 col-md-2"><input type="number" class="form-control" name="righe[{{ $i }}][quantita]" step="0.01" min="0.01" placeholder="Quantità" aria-label="Quantità" value="{{ $riga['quantita'] ?? 1 }}"></div>
                <div class="col-8 col-md-3"><input type="number" class="form-control" name="righe[{{ $i }}][prezzo]" step="0.01" min="0.01" placeholder="Prezzo senza IVA" aria-label="Prezzo unitario senza IVA" value="{{ $riga['prezzo'] ?? '' }}"></div>
            </div>
        @endforeach
    </div>
    <button type="button" class="btn btn-sm btn-outline-secondary" id="aggiungiRiga"><i class="bi bi-plus-lg me-1"></i>Aggiungi riga</button>

    <h2 class="h5 mt-4">IVA</h2>
    <div class="row g-3">
        <div class="col-6 col-md-2">
            <label class="form-label" for="aliquota_iva">Aliquota *</label>
            <select class="form-select" id="aliquota_iva" name="aliquota_iva">
                @foreach (AsdFiscoSettings::ALIQUOTE_IVA as $aliquota)<option value="{{ $aliquota }}" @selected((float) $v('aliquota_iva') === (float) $aliquota)>{{ $aliquota }}%</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-4">
            <label class="form-label" for="esigibilita">Versamento dell'IVA</label>
            <select class="form-select" id="esigibilita" name="esigibilita">
                @foreach (FatturaEmessa::ESIGIBILITA as $codice => $nome)<option value="{{ $codice }}" @selected($v('esigibilita') === $codice)>{{ $nome }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="natura_iva">Natura, se l'aliquota è 0</label>
            <select class="form-select" id="natura_iva" name="natura_iva">
                <option value="">Nessuna</option>
                @foreach (AsdFiscoSettings::NATURE_IVA as $codice => $nome)<option value="{{ $codice }}" @selected($v('natura_iva') === $codice)>{{ $nome }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-8">
            <label class="form-label" for="riferimento_normativo">Norma, se l'aliquota è 0</label>
            <input type="text" class="form-control" id="riferimento_normativo" name="riferimento_normativo" maxlength="100" value="{{ $v('riferimento_normativo') }}">
        </div>
        <div class="col-md-4 align-self-end">
            <div class="form-check">
                <input type="checkbox" class="form-check-input" id="bollo" name="bollo" value="1" @checked($v('bollo'))>
                <label class="form-check-label" for="bollo">Bollo virtuale di 2 €</label>
            </div>
        </div>
    </div>
    <p class="form-text">Enti del Terzo settore e associazioni sportive sono spesso esenti dal bollo: in caso di dubbio chiedi al consulente.</p>

    <button type="submit" class="btn btn-primary mt-2">Salva bozza</button>
    <a href="{{ $fattura->exists ? route('fatture.show', $fattura) : route('fatture.index') }}" class="btn btn-outline-secondary mt-2">Annulla</a>
</form>
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    var righe = document.getElementById('righe');
    document.getElementById('aggiungiRiga').addEventListener('click', function () {
        var nuova = righe.querySelector('[data-riga]').cloneNode(true);
        var n = righe.querySelectorAll('[data-riga]').length;
        nuova.querySelectorAll('input').forEach(function (campo) {
            campo.name = campo.name.replace(/\[\d+\]/, '[' + n + ']');
            campo.value = campo.name.indexOf('quantita') > -1 ? 1 : '';
        });
        righe.appendChild(nuova);
        nuova.querySelector('input').focus();
    });
    var tipo = document.getElementById('tipo');
    var mostra = function () { document.querySelector('[data-solo-nota]').hidden = tipo.value !== 'TD04'; };
    tipo.addEventListener('change', mostra);
    mostra();
})();
</script>
@endpush
