{{-- Dati di una fattura ricevuta: $f null per una nuova --}}
@php($k = $f?->id ?? 'nuova')
@php($val = fn (string $campo) => $f ? $f->{$campo} : old($campo))
<div class="row g-2">
    <div class="col-12 col-md-6"><label class="form-label small mb-1" for="fornitore-{{ $k }}">Fornitore *</label><input type="text" class="form-control form-control-sm" id="fornitore-{{ $k }}" name="fornitore" maxlength="200" required value="{{ $val('fornitore') }}"></div>
    <div class="col-12 col-md-6"><label class="form-label small mb-1" for="contatto-{{ $k }}">Contatto collegato</label>
        <select class="form-select form-select-sm" id="contatto-{{ $k }}" name="contatto_esterno_id"><option value="">Nessuno</option>@foreach ($fornitori as $id => $nome)<option value="{{ $id }}" @selected($val('contatto_esterno_id') === $id)>{{ $nome }}</option>@endforeach</select></div>
    <div class="col-6 col-md-4"><label class="form-label small mb-1" for="numero-{{ $k }}">Numero *</label><input type="text" class="form-control form-control-sm" id="numero-{{ $k }}" name="numero" maxlength="50" required value="{{ $val('numero') }}"></div>
    <div class="col-6 col-md-4"><label class="form-label small mb-1" for="datafattura-{{ $k }}">Data *</label><input type="date" class="form-control form-control-sm" id="datafattura-{{ $k }}" name="data" required value="{{ $f ? $f->data->toDateString() : old('data') }}"></div>
    <div class="col-6 col-md-4"><label class="form-label small mb-1" for="scadenza-{{ $k }}">Scadenza</label><input type="date" class="form-control form-control-sm" id="scadenza-{{ $k }}" name="scadenza" value="{{ $f ? $f->scadenza?->toDateString() : old('scadenza') }}"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="totale-{{ $k }}">Totale *</label><input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="totale-{{ $k }}" name="totale" required value="{{ $val('totale') }}"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="imposta-{{ $k }}">di cui IVA</label><input type="number" step="0.01" min="0" class="form-control form-control-sm" id="imposta-{{ $k }}" name="imposta" value="{{ $val('imposta') }}"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="ritenuta-{{ $k }}">Ritenuta d'acconto</label><input type="number" step="0.01" min="0" class="form-control form-control-sm" id="ritenuta-{{ $k }}" name="ritenuta" value="{{ $val('ritenuta') }}"></div>
    <div class="col-12"><label class="form-label small mb-1" for="descrizione-{{ $k }}">Descrizione</label><input type="text" class="form-control form-control-sm" id="descrizione-{{ $k }}" name="descrizione" maxlength="255" value="{{ $val('descrizione') }}"></div>
</div>
