{{-- Conto per il bonifico, facoltativo: $conto è il rimborso già registrato, null per uno nuovo --}}
@php($k = $conto->id ?? 'nuovo')
{{-- Nella stessa pagina ci sono più conti: errori e valori riscritti sono solo di quello inviato --}}
@php($suo = old('conto_di') === $k)
<input type="hidden" name="conto_di" value="{{ $k }}">
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <label class="form-label" for="iban-{{ $k }}">IBAN per il bonifico (facoltativo)</label>
        <input type="text" class="form-control @if ($suo && $errors->has('iban')) is-invalid @endif" id="iban-{{ $k }}" name="iban" maxlength="42" autocomplete="off" value="{{ $suo ? old('iban') : $conto?->iban }}">
        @if ($suo && $errors->has('iban'))<div class="invalid-feedback">{{ $errors->first('iban') }}</div>@endif
    </div>
    <div class="col-md-6">
        <label class="form-label" for="intestatario-{{ $k }}">Intestatario del conto, se è un'altra persona</label>
        <input type="text" class="form-control @if ($suo && $errors->has('intestatario_conto')) is-invalid @endif" id="intestatario-{{ $k }}" name="intestatario_conto" maxlength="70" autocomplete="off" value="{{ $suo ? old('intestatario_conto') : $conto?->intestatario_conto }}">
        @if ($suo && $errors->has('intestatario_conto'))<div class="invalid-feedback">{{ $errors->first('intestatario_conto') }}</div>@endif
    </div>
</div>
