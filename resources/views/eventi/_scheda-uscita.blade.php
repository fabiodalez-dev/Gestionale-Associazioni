{{-- Scheda dell'uscita: $evento può essere null. Chiusa finché non c'è scritto niente --}}
@php
    $scheda = old('scheda_uscita', $evento?->scheda_uscita);
    $scheda = is_array($scheda) ? array_filter($scheda, is_scalar(...)) : [];
    $aperta = array_filter($scheda, filled(...)) !== [] || $errors->has('scheda_uscita.*');
@endphp
<details class="border rounded p-3 mb-3" @if ($aperta) open @endif>
    <summary class="fw-semibold">Dettagli dell'uscita e accessibilità (facoltativo)</summary>
    <p class="form-text">Compaiono in un riquadro nella pagina dell'evento, solo per le voci che scrivi. L'equipaggiamento è anche nel promemoria del giorno prima.</p>
    <div class="mb-3">
        <label for="uscita_difficolta" class="form-label">Difficoltà</label>
        <input type="text" class="form-control @error('scheda_uscita.difficolta') is-invalid @enderror" id="uscita_difficolta" name="scheda_uscita[difficolta]" value="{{ $scheda['difficolta'] ?? '' }}" maxlength="60" list="difficoltaUscita" autocomplete="off">
        <datalist id="difficoltaUscita">
            @foreach (\App\Models\Evento::DIFFICOLTA_USCITA as $difficolta)<option value="{{ $difficolta }}"></option>@endforeach
        </datalist>
        @error('scheda_uscita.difficolta')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="row g-2 mb-3">
        @foreach (['distanza_km' => ['Distanza (km)', 'decimal', '8,5'], 'dislivello_m' => ['Salita (metri)', 'numeric', '450'], 'durata_ore' => ['Durata (ore)', 'decimal', '4']] as $campo => [$etichetta, $tastiera, $esempio])
            <div class="col-sm-4">
                <label for="uscita_{{ $campo }}" class="form-label">{{ $etichetta }}</label>
                <input type="text" inputmode="{{ $tastiera }}" class="form-control @error('scheda_uscita.'.$campo) is-invalid @enderror" id="uscita_{{ $campo }}" name="scheda_uscita[{{ $campo }}]" value="{{ str_replace('.', ',', (string) ($scheda[$campo] ?? '')) }}" maxlength="6" placeholder="{{ $esempio }}">
                @error('scheda_uscita.'.$campo)<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endforeach
    </div>
    @foreach ([
        'equipaggiamento' => ['Equipaggiamento', 'Scarponcini, giacca antipioggia, un litro e mezzo d\'acqua; guanti e sacchi li portiamo noi'],
        'accessibilita_motoria' => ['Accessibilità motoria', 'Gradini, pendenze, passeggini, joëlette, servizi igienici'],
        'accessibilita_sensoriale' => ['Accessibilità sensoriale', 'Interprete LIS, guida a voce, materiali da toccare'],
        'trasporto_pubblico' => ['Arrivare con i mezzi pubblici', 'Bus 12, fermata Bivio, a 300 metri dal ritrovo'],
    ] as $campo => [$etichetta, $esempio])
        <div class="mb-3">
            <label for="uscita_{{ $campo }}" class="form-label">{{ $etichetta }}</label>
            <textarea class="form-control @error('scheda_uscita.'.$campo) is-invalid @enderror" id="uscita_{{ $campo }}" name="scheda_uscita[{{ $campo }}]" rows="2" maxlength="500" placeholder="{{ $esempio }}">{{ $scheda[$campo] ?? '' }}</textarea>
            @error('scheda_uscita.'.$campo)<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    @endforeach
</details>
