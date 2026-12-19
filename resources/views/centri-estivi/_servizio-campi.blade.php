{{-- Campi di un servizio opzionale (#112). $chiave identifica il modulo:
     i valori respinti tornano solo nel modulo che li ha inviati. --}}
@php
    /** @var \App\Models\ServizioCentroEstivo|null $servizio */
    $mio = old('_form') === $chiave;
    $valore = fn (string $campo, $predefinito = null) => $mio ? old($campo, $predefinito) : $predefinito;
    $errore = fn (string $campo) => $mio && $errors->has($campo);
    $perPeriodo = (string) $valore('per_periodo', ($servizio?->per_periodo ?? true) ? '1' : '0');
@endphp
<input type="hidden" name="_form" value="{{ $chiave }}">
<div class="row g-2">
    <div class="col-12 col-md-3">
        <label class="form-label small mb-1" for="{{ $chiave }}-nome">Nome *</label>
        <input type="text" class="form-control form-control-sm {{ $errore('nome') ? 'is-invalid' : '' }}" id="{{ $chiave }}-nome" name="nome" maxlength="100" required
               value="{{ $valore('nome', $servizio?->nome) }}" placeholder="Es. Mensa">
        @if ($errore('nome'))<div class="invalid-feedback">{{ $errors->first('nome') }}</div>@endif
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="{{ $chiave }}-descrizione">Descrizione</label>
        <input type="text" class="form-control form-control-sm {{ $errore('descrizione') ? 'is-invalid' : '' }}" id="{{ $chiave }}-descrizione" name="descrizione" maxlength="255"
               value="{{ $valore('descrizione', $servizio?->descrizione) }}" placeholder="Es. dalle 7:30">
        @if ($errore('descrizione'))<div class="invalid-feedback">{{ $errors->first('descrizione') }}</div>@endif
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="{{ $chiave }}-prezzo">Prezzo (€) *</label>
        <input type="number" step="0.01" min="0" class="form-control form-control-sm {{ $errore('prezzo') ? 'is-invalid' : '' }}" id="{{ $chiave }}-prezzo" name="prezzo" required
               value="{{ $valore('prezzo', $servizio?->prezzo) }}">
        @if ($errore('prezzo'))<div class="invalid-feedback">{{ $errors->first('prezzo') }}</div>@endif
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label small mb-1" for="{{ $chiave }}-per-periodo">Il prezzo vale</label>
        <select class="form-select form-select-sm" id="{{ $chiave }}-per-periodo" name="per_periodo">
            <option value="1" @selected($perPeriodo === '1')>per ogni periodo scelto</option>
            <option value="0" @selected($perPeriodo === '0')>una tantum</option>
        </select>
    </div>
</div>
