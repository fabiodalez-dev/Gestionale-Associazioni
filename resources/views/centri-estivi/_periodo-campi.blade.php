{{-- Campi di un periodo (#112). $chiave identifica il modulo: i valori
     respinti dalla validazione tornano solo nel modulo che li ha inviati. --}}
@php
    /** @var \App\Models\PeriodoCentroEstivo|null $periodo */
    $mio = old('_form') === $chiave;
    $valore = fn (string $campo, $predefinito = null) => $mio ? old($campo, $predefinito) : $predefinito;
    $errore = fn (string $campo) => $mio && $errors->has($campo);
@endphp
<input type="hidden" name="_form" value="{{ $chiave }}">
<div class="row g-2">
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="{{ $chiave }}-nome">Nome *</label>
        <input type="text" class="form-control form-control-sm {{ $errore('nome') ? 'is-invalid' : '' }}" id="{{ $chiave }}-nome" name="nome" maxlength="100" required
               value="{{ $valore('nome', $periodo?->nome) }}" placeholder="Es. Settimana 1">
        @if ($errore('nome'))<div class="invalid-feedback">{{ $errors->first('nome') }}</div>@endif
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="{{ $chiave }}-inizio">Dal *</label>
        <input type="date" class="form-control form-control-sm {{ $errore('data_inizio') ? 'is-invalid' : '' }}" id="{{ $chiave }}-inizio" name="data_inizio" required
               value="{{ $valore('data_inizio', $periodo?->data_inizio?->toDateString()) }}">
        @if ($errore('data_inizio'))<div class="invalid-feedback">{{ $errors->first('data_inizio') }}</div>@endif
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="{{ $chiave }}-fine">Al *</label>
        <input type="date" class="form-control form-control-sm {{ $errore('data_fine') ? 'is-invalid' : '' }}" id="{{ $chiave }}-fine" name="data_fine" required
               value="{{ $valore('data_fine', $periodo?->data_fine?->toDateString()) }}">
        @if ($errore('data_fine'))<div class="invalid-feedback">{{ $errors->first('data_fine') }}</div>@endif
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="{{ $chiave }}-posti">Posti *</label>
        <input type="number" min="1" max="10000" class="form-control form-control-sm {{ $errore('posti') ? 'is-invalid' : '' }}" id="{{ $chiave }}-posti" name="posti" required
               value="{{ $valore('posti', $periodo?->posti) }}">
        @if ($errore('posti'))<div class="invalid-feedback">{{ $errors->first('posti') }}</div>@endif
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="{{ $chiave }}-prezzo">Prezzo (€) *</label>
        <input type="number" step="0.01" min="0" class="form-control form-control-sm {{ $errore('prezzo') ? 'is-invalid' : '' }}" id="{{ $chiave }}-prezzo" name="prezzo" required
               value="{{ $valore('prezzo', $periodo?->prezzo) }}">
        @if ($errore('prezzo'))<div class="invalid-feedback">{{ $errors->first('prezzo') }}</div>@endif
    </div>
</div>
