{{-- Regole per la prenotazione da parte dei soci (nella modale dello spazio) --}}
<hr>
<div class="form-check form-switch">
    <input type="hidden" name="prenotabile_soci" value="0">
    <input class="form-check-input" type="checkbox" role="switch" id="spazio_prenotabile_soci" name="prenotabile_soci" value="1" @checked(old('prenotabile_soci'))>
    <label class="form-check-label" for="spazio_prenotabile_soci">I soci lo prenotano dall'area riservata</label>
</div>
<div id="spazio_regole_soci" class="mt-3" @if (! old('prenotabile_soci')) hidden @endif>
    <div class="row g-3">
        @foreach ([
            'soci_dalle' => ['Dalle', 'time', '', ''],
            'soci_alle' => ['Alle', 'time', '', ''],
            'soci_durata' => ['Durata (minuti)', 'number', 'min="15" max="720"', 60],
            'soci_tariffa' => ['Tariffa (€)', 'number', 'min="0" step="0.01"', 0],
            'soci_anticipo_giorni' => ['Anticipo massimo (giorni)', 'number', 'min="1" max="365"', 30],
            'soci_max_settimana' => ['Massimo a settimana', 'number', 'min="1" max="50" placeholder="Nessun limite"', ''],
            'soci_ore_annullo' => ['Annullo fino a (ore prima)', 'number', 'min="0" max="720"', 24],
            'soci_ore_pagamento' => ['Ore per pagare', 'number', 'min="1" max="720" placeholder="Nessun termine"', ''],
        ] as $campo => [$etichetta, $tipo, $attributi, $predefinito])
            <div class="col-6">
                <label class="form-label" for="spazio_{{ $campo }}">{{ $etichetta }}</label>
                <input type="{{ $tipo }}" class="form-control @error($campo) is-invalid @enderror" id="spazio_{{ $campo }}" name="{{ $campo }}" {!! $attributi !!} value="{{ old($campo, $predefinito) }}">
                @error($campo)<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endforeach
        <div class="col-12 form-text mt-1">Se la quota non arriva in tempo l'orario torna libero; se un pagamento online è già aperto si aspetta un giorno. Per chiudere a mezzanotte scrivi 00:00.</div>
        <fieldset class="col-12">
            <legend class="form-label fs-6">Giorni (nessuno = tutti)</legend>
            @foreach (['Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab', 'Dom'] as $i => $giorno)
                <div class="form-check form-check-inline">
                    <input class="form-check-input spazio-giorno" type="checkbox" id="spazio_giorno_{{ $i + 1 }}" name="soci_giorni[]" value="{{ $i + 1 }}" @checked(in_array($i + 1, array_map(intval(...), (array) old('soci_giorni')), true))>
                    <label class="form-check-label" for="spazio_giorno_{{ $i + 1 }}">{{ $giorno }}</label>
                </div>
            @endforeach
        </fieldset>
        <div class="col-12">
            <label class="form-label" for="spazio_soci_natura">Natura fiscale dell'incasso</label>
            <select class="form-select" id="spazio_soci_natura" name="soci_natura">
                <option value="">Non indicata</option>
                @foreach (\App\Settings\AsdFiscoSettings::NATURE as $valore => $etichetta)<option value="{{ $valore }}" @selected(old('soci_natura') === $valore)>{{ $etichetta }}</option>@endforeach
            </select>
            <div class="form-text">Far pagare l'uso di uno spazio può essere attività commerciale: chiedi al consulente.</div>
        </div>
        <div class="col-12"><div class="form-check form-switch">
            <input type="hidden" name="soci_approvazione" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="spazio_soci_approvazione" name="soci_approvazione" value="1" @checked(old('soci_approvazione'))>
            <label class="form-check-label" for="spazio_soci_approvazione">La segreteria approva ogni richiesta</label>
        </div></div>
    </div>
</div>
