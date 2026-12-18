{{--
    Campi del tesseramento sportivo (#100), condivisi dal form di aggiunta e
    da quelli di modifica. $prefisso rende unici gli id e viaggia nel campo
    _modulo: old() vale solo per il form che ha inviato la richiesta, perché
    tutti i form hanno gli stessi nomi di campo.
--}}
@php
    $inviato = old('_modulo') === $prefisso;
    $valore = fn (string $campo, ?string $predefinito = null) => match (true) {
        // un array forzato nel campo non arriva nella pagina
        $inviato => is_scalar($vecchio = old($campo, $predefinito)) ? (string) $vecchio : null,
        $tesseramento === null => $predefinito,
        default => $tesseramento->{$campo},
    };
@endphp
<input type="hidden" name="_modulo" value="{{ $prefisso }}">
<div class="col-md-2">
    <label class="form-label small mb-1" for="{{ $prefisso }}-ente_tipo">Tipo di ente *</label>
    <select class="form-select form-select-sm" id="{{ $prefisso }}-ente_tipo" name="ente_tipo" required>
        @foreach (\App\Models\TesseramentoSportivo::TIPI_ENTE as $tipoEnteKey => $tipoEnteLabel)
            <option value="{{ $tipoEnteKey }}" @selected($valore('ente_tipo', 'EPS') === $tipoEnteKey)>{{ $tipoEnteLabel }}</option>
        @endforeach
    </select>
</div>
<div class="col-md-3">
    <label class="form-label small mb-1" for="{{ $prefisso }}-ente_nome">Ente *</label>
    <input type="text" class="form-control form-control-sm" id="{{ $prefisso }}-ente_nome" name="ente_nome" maxlength="150" required
           list="entiSportiviUsati" placeholder="es. FIPAV, UISP, CSI" value="{{ $valore('ente_nome') }}">
</div>
<div class="col-md-2">
    <label class="form-label small mb-1" for="{{ $prefisso }}-numero_tessera">N. tessera ente</label>
    <input type="text" class="form-control form-control-sm" id="{{ $prefisso }}-numero_tessera" name="numero_tessera" maxlength="50"
           value="{{ $valore('numero_tessera') }}">
</div>
<div class="col-md-2">
    <label class="form-label small mb-1" for="{{ $prefisso }}-disciplina">Disciplina</label>
    <input type="text" class="form-control form-control-sm" id="{{ $prefisso }}-disciplina" name="disciplina" maxlength="100"
           list="disciplineSportiveUsate" value="{{ $valore('disciplina') }}">
</div>
<div class="col-md-2">
    <label class="form-label small mb-1" for="{{ $prefisso }}-stagione">Stagione</label>
    <input type="text" class="form-control form-control-sm" id="{{ $prefisso }}-stagione" name="stagione" maxlength="20"
           placeholder="2026/2027" pattern="\d{4}(\s*[\/\-]\s*\d{4})?" value="{{ $valore('stagione', $stagioneProposta) }}">
</div>
