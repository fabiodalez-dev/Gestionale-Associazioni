{{-- Statuto e consensi aggiuntivi configurati dall'associazione (RegistroConsensi), campi consensi[chiave]. --}}
@php
    $documentiModulo = app(\App\Services\Moduli\DocumentiModulo::class);
    $statutoModulo = $documentiModulo->statuto($associazione);
    $campoDocumenti = \App\Services\Moduli\RegistroConsensi::CAMPO_DOCUMENTI;
@endphp
{{-- Se i documenti cambiano mentre si compila, l'invio chiede di rileggerli --}}
@foreach (array_filter(['statuto' => $documentiModulo->statutoDaAccettare($associazione), 'informativa' => $documentiModulo->informativa($associazione)]) as $nomeDocumento => $documentoMostrato)
    <input type="hidden" name="{{ $campoDocumenti }}[{{ $nomeDocumento }}]" value="{{ $documentoMostrato->id }}">
@endforeach
@if ($errors->has($campoDocumenti.'.*'))
    <div class="alert alert-warning py-2 small" role="alert">{{ $errors->first($campoDocumenti.'.*') }}</div>
@endif
@if ($statutoModulo !== null && ! $associazione->moduli()->accetta_statuto)
    <p class="mb-2"><a href="{{ $documentiModulo->link($associazione, $statutoModulo) }}" target="_blank" rel="noopener">{{ __('Leggi lo Statuto dell\'associazione') }}</a></p>
@endif
@foreach (app(\App\Services\Moduli\RegistroConsensi::class)->elenco($associazione) as $consenso)
    @php
        $idConsenso = 'consenso_'.$consenso['chiave'];
        $erroreConsenso = $errors->first('consensi.'.$consenso['chiave']);
    @endphp
    <div class="form-check mb-2">
        <input class="form-check-input @if ($erroreConsenso) is-invalid @endif" type="checkbox" id="{{ $idConsenso }}"
               name="consensi[{{ $consenso['chiave'] }}]" value="1" @checked(old('consensi.'.$consenso['chiave'])) @required($consenso['obbligatorio'])>
        <label class="form-check-label" for="{{ $idConsenso }}">
            {{ $consenso['testo'] }}
            @if ($consenso['link_url'])
                <a href="{{ $consenso['link_url'] }}" target="_blank" rel="noopener">— {{ __('dettagli') }}</a>
            @endif
            @if ($consenso['obbligatorio'])<span class="text-danger ms-1" aria-hidden="true">*</span>@else<span class="text-muted small ms-1">({{ __('facoltativo') }})</span>@endif
        </label>
        @if ($consenso['chiave'] === \App\Services\Moduli\RegistroConsensi::CHIAVE_STATUTO && ($familiariAmmessi ?? 0) > 0)
            <div class="form-text">{{ __('Vale anche per i familiari minorenni che iscrivi con questo modulo, come genitore o tutore.') }}</div>
        @endif
        @if ($erroreConsenso)<div class="invalid-feedback d-block">{{ $erroreConsenso }}</div>@endif
    </div>
@endforeach
