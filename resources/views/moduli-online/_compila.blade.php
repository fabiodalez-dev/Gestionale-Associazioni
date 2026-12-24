{{-- Domande di un modulo online: $modulo, $firmatario (nome proposto per la firma) --}}
@error('modulo')<div class="alert alert-danger">{{ $message }}</div>@enderror
@foreach ($modulo->campi as $campo)
    @php
        $chiave = 'risposte.'.$campo['id'];
        $nome = 'risposte['.$campo['id'].']';
        $idCampo = 'campo-'.$campo['id'];
        $attributi = new \Illuminate\View\ComponentAttributeBag(array_filter(['id' => $idCampo, 'name' => $nome, 'required' => $campo['obbligatorio'], 'aria-describedby' => $campo['aiuto'] ? $idCampo.'-aiuto' : null]));
        $errore = $errors->has($chiave) ? ' is-invalid' : '';
    @endphp
    <div class="mb-3">
        @if ($campo['tipo'] === 'firma')
            @include('moduli-online._firma')
        @elseif ($campo['tipo'] === 'checkbox')
            <div class="form-check">
                <input type="checkbox" value="1" class="form-check-input{{ $errore }}" @checked(old($chiave)) {{ $attributi }}>
                <label class="form-check-label" for="{{ $idCampo }}">{{ $campo['etichetta'] }} @if ($campo['obbligatorio'])<span class="text-danger">*</span>@endif</label>
            </div>
        @else
            <label class="form-label" for="{{ $idCampo }}">{{ $campo['etichetta'] }} @if ($campo['obbligatorio'])<span class="text-danger">*</span>@endif</label>
            @if ($campo['tipo'] === 'textarea')
                <textarea class="form-control{{ $errore }}" rows="4" maxlength="1000" {{ $attributi }}>{{ old($chiave) }}</textarea>
            @elseif ($campo['tipo'] === 'select')
                <select class="form-select{{ $errore }}" {{ $attributi }}><option value="">—</option>@foreach ($campo['opzioni'] as $opzione)<option value="{{ $opzione }}" @selected(old($chiave) === $opzione)>{{ $opzione }}</option>@endforeach</select>
            @elseif ($campo['tipo'] === 'file')
                <input type="file" class="form-control{{ $errore }}" accept=".pdf,.jpg,.jpeg,.png,.webp" {{ $attributi }}>
            @else
                <input type="{{ $campo['tipo'] }}" class="form-control{{ $errore }}" value="{{ old($chiave) }}" @if ($campo['tipo'] === 'number') step="any" @endif {{ $attributi }}>
            @endif
        @endif
        @error($chiave)<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        @if ($campo['aiuto'])<div class="form-text" id="{{ $idCampo }}-aiuto">{{ $campo['aiuto'] }}</div>@endif
    </div>
@endforeach
<div class="border rounded p-3 mb-3">
    <h2 class="h6">{{ __('Uso dei tuoi dati') }}</h2>
    <p class="small mb-2">{!! nl2br(e($modulo->informativa)) !!}</p>
    <p class="small text-muted">{{ __('Le risposte sono cancellate dopo :giorni giorni.', ['giorni' => $modulo->giorni_conservazione]) }} <a href="{{ route('privacy-policy.show', $modulo->associazione_id) }}" target="_blank" rel="noopener">{{ __('informativa sulla privacy') }}</a></p>
    <input type="hidden" name="condizioni" value="{{ $modulo->condizioni() }}">
    @error('condizioni')<div class="alert alert-warning py-2">{{ $message }}</div>@enderror
    <div class="form-check">
        <input type="checkbox" class="form-check-input @error('consenso') is-invalid @enderror" id="consenso" name="consenso" value="1" required @checked(old('consenso'))>
        <label class="form-check-label" for="consenso">{{ __('Ho letto e accetto') }} <span class="text-danger">*</span></label>
        @error('consenso')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>
<button type="submit" class="btn btn-primary">{{ __('Invia') }}</button>
@if ($modulo->haCampo('firma'))
    @push('scripts')<script src="{{ asset('assets/js/firma-canvas.js') }}" defer></script>@endpush
@endif
