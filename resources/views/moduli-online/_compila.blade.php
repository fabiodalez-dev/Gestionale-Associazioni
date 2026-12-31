{{-- Domande di un modulo online: $modulo, $firmatario (nome proposto per la firma) --}}
@error('modulo')<div class="alert alert-danger">{{ $message }}</div>@enderror
@if ($modulo->senza_socio)
    <div class="alert alert-info">{{ __('La risposta non viene collegata a nessun socio, nemmeno se hai fatto l\'accesso. Per restare anonimo non scrivere il tuo nome nelle risposte e manda foto, non PDF: dalle foto togliamo il luogo e gli altri dati nascosti, dai PDF no.') }}</div>
    @php $firmatario = null; @endphp
@elseif (filled($firmatario ?? null))
    <p class="text-muted">{{ __('Rispondi come :nome: la risposta resta collegata alla tua scheda.', ['nome' => $firmatario]) }}</p>
@endif
@foreach ($modulo->campi as $campo)
    @php
        $chiave = 'risposte.'.$campo['id'];
        $nome = 'risposte['.$campo['id'].']';
        $idCampo = 'campo-'.$campo['id'];
        $attributi = new \Illuminate\View\ComponentAttributeBag(array_filter(['id' => $idCampo, 'name' => $nome, 'required' => $campo['obbligatorio'], 'aria-describedby' => trim(($campo['tipo'] === 'coordinate' ? $idCampo.'-formato ' : '').($campo['aiuto'] ? $idCampo.'-aiuto' : ''))]));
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
            @elseif ($campo['tipo'] === 'coordinate')
                <input type="text" class="form-control{{ $errore }}" value="{{ old($chiave) }}" maxlength="60" placeholder="45.464200, 9.190000" autocomplete="off" {{ $attributi }}>
                <div class="form-text" id="{{ $idCampo }}-formato">{{ __('Latitudine e longitudine, come le copi da una mappa.') }}</div>
                {{-- Nella pagina incorporata il browser non dà la posizione: il pulsante non serve --}}
                @if (\App\Support\PaginaIncorporata::origine(request()) === null)
                    @php request()->attributes->set(\App\Http\Middleware\SecurityHeaders::POSIZIONE, true); @endphp
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-1" hidden data-posizione="{{ $idCampo }}" data-stato="{{ $idCampo }}-stato" data-attesa="{{ __('Cerco la posizione…') }}" data-fatto="{{ __('Posizione trovata, precisa a circa :metri metri. Controllala prima di inviare.') }}" data-errore="{{ __('Il browser non dà la posizione: controlla il permesso, o scrivila a mano.') }}"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>{{ __('Usa la mia posizione') }}</button>
                    <span class="small text-muted" id="{{ $idCampo }}-stato" role="status"></span>
                    @pushOnce('scripts', 'posizione')
                        <script src="{{ asset('assets/js/posizione.js') }}" defer></script>
                    @endPushOnce
                @endif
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
