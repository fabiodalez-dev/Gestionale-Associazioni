{{-- Riquadro «Testo e contrasto». $url: dove salvarlo sul profilo, null se nessuno è collegato. $classePulsante: predefinita quella delle intestazioni. --}}
<button type="button" class="{{ $classePulsante ?? 'topbar-btn' }} aspetto-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
        aria-label="{{ __('Testo e contrasto') }}" title="{{ __('Testo e contrasto') }}">
    <i class="bi bi-type" aria-hidden="true"></i>
</button>
<div class="dropdown-menu dropdown-menu-end aspetto-menu" data-aspetto-scelte @if ($url ?? null) data-url="{{ $url }}" @endif>
    <fieldset>
        <legend>{{ __('Misura del testo') }}</legend>
        @foreach (['' => __('Normale'), 'grande' => __('Grande'), 'molto-grande' => __('Molto grande')] as $valore => $etichetta)
            <div class="form-check">
                <input class="form-check-input" type="radio" name="aspetto_testo" id="aspetto-{{ $valore ?: 'normale' }}" value="{{ $valore }}" autocomplete="off">
                <label class="form-check-label" for="aspetto-{{ $valore ?: 'normale' }}" data-misura="{{ $valore }}">{{ $etichetta }}</label>
            </div>
        @endforeach
    </fieldset>
    <fieldset>
        <legend>{{ __('Per leggere meglio') }}</legend>
        @foreach (['contrasto' => __('Contrasto alto'), 'link' => __('Link sottolineati')] as $valore => $etichetta)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="aspetto-{{ $valore }}" value="{{ $valore }}" autocomplete="off">
                <label class="form-check-label" for="aspetto-{{ $valore }}">{{ $etichetta }}</label>
            </div>
        @endforeach
    </fieldset>
</div>
