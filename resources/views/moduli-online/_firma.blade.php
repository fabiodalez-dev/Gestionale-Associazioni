{{-- Riquadro della firma: $campo, $firmatario --}}
<fieldset class="border rounded p-3" data-firma-modulo>
    <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">{{ $campo['etichetta'] }} @if ($campo['obbligatorio'])<span class="text-danger">*</span>@endif</legend>
    <label for="campo-firma_nome" class="form-label">{{ __('Nome e cognome di chi firma') }}</label>
    <input type="text" name="firma_nome" id="campo-firma_nome" maxlength="150" autocomplete="name" value="{{ old('firma_nome', $firmatario ?? '') }}" class="form-control mb-3 @error('firma_nome') is-invalid @enderror">
    @error('firma_nome')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    <div class="form-label" id="etichetta-firma">{{ __('Firma nel riquadro con il dito o con il mouse') }}</div>
    <canvas class="firma-canvas d-block w-100 border rounded bg-white" height="180" style="height: 180px; touch-action: none;" role="img" aria-labelledby="etichetta-firma" data-firma-canvas></canvas>
    <input type="hidden" name="firma_png" value="" data-firma-valore>
    <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
        <span class="small text-muted" data-firma-stato aria-live="polite" data-acquisita="{{ __('Firma acquisita.') }}" data-nessuna="{{ __('Nessuna firma.') }}" data-cambiato="{{ __('Lo schermo è cambiato: firma di nuovo.') }}">{{ __('Nessuna firma.') }}</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-firma-cancella>{{ __('Cancella') }}</button>
    </div>
    @error('firma_png')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    <div class="form-check mt-2" data-firma-digitata>
        <input class="form-check-input" type="checkbox" name="firma_digitata" value="1" id="campo-firma_digitata" aria-describedby="aiuto-firma_digitata" @checked(old('firma_digitata') === '1')>
        <label class="form-check-label" for="campo-firma_digitata">{{ __('Firmo scrivendo il mio nome qui sopra, invece di firmare nel riquadro') }}</label>
        <div class="form-text" id="aiuto-firma_digitata">{{ __('Vale come la firma disegnata: con il nome registriamo gli stessi dati. Se firmi anche nel riquadro vale il disegno.') }}</div>
    </div>
</fieldset>
