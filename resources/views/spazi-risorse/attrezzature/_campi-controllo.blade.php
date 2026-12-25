{{-- Campi di un controllo: $controllo (null se è nuovo), $modulo (nome del modulo, per i valori rimandati dopo un errore) --}}
@php($vecchio = fn (string $campo, mixed $valore = null) => old('_modulo') === $modulo ? old($campo) : $valore)
<input type="hidden" name="_modulo" value="{{ $modulo }}">
<div class="row g-2">
    <div class="col-md-4">
        <label class="form-label" for="{{ $modulo }}-tipo">Controllo</label>
        <input type="text" class="form-control" id="{{ $modulo }}-tipo" name="tipo" maxlength="100" required placeholder="Es. revisione, assicurazione, batteria" value="{{ $vecchio('tipo', $controllo?->tipo) }}">
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="{{ $modulo }}-ogni">Ogni quanti mesi</label>
        <input type="number" class="form-control" id="{{ $modulo }}-ogni" name="ogni_mesi" min="1" max="240" placeholder="Una volta sola" value="{{ $vecchio('ogni_mesi', $controllo?->ogni_mesi) }}">
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="{{ $modulo }}-data">Prossima data</label>
        <input type="date" class="form-control" id="{{ $modulo }}-data" name="prossima_data" @required($controllo === null) value="{{ $vecchio('prossima_data', $controllo?->prossima_data?->toDateString()) }}">
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $modulo }}-fornitore">Fornitore</label>
        <input type="text" class="form-control" id="{{ $modulo }}-fornitore" name="fornitore" maxlength="150" value="{{ $vecchio('fornitore', $controllo?->fornitore) }}">
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="{{ $modulo }}-costo">Costo previsto (€)</label>
        <input type="text" inputmode="decimal" class="form-control" id="{{ $modulo }}-costo" name="costo_previsto" placeholder="0,00" value="{{ $vecchio('costo_previsto', $controllo?->costo_previsto) }}">
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="{{ $modulo }}-giorni">Email giorni prima</label>
        <input type="number" class="form-control" id="{{ $modulo }}-giorni" name="promemoria_giorni" min="1" max="365" placeholder="Nessuna email" value="{{ $vecchio('promemoria_giorni', $controllo?->promemoria_giorni) }}">
    </div>
    <div class="col-12 form-text">Ogni quanto e quando lo decidi tu. Senza i mesi il controllo si fa una volta sola. L'email va agli amministratori.</div>
    <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
</div>
