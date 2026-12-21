{{-- Sesso e luogo di nascita (issue #59): compilati dal codice fiscale solo se vuoti.
     Variabili: $valori (Socio|null), $req e $star (closure dei campi obbligatori),
     $colonna (classe di colonna, facoltativa). --}}
@php
    $colonna = $colonna ?? 'col-md-3';
@endphp
<div class="{{ $colonna }}">
    <label class="form-label" for="sesso">Sesso{{ $star('sesso') }}</label>
    <select class="form-select @error('sesso') is-invalid @enderror" id="sesso" name="sesso" data-cf-campo="sesso" @required($req('sesso'))>
        <option value="">—</option>
        <option value="F" @selected(old('sesso', $valori->sesso ?? '') === 'F')>Femmina</option>
        <option value="M" @selected(old('sesso', $valori->sesso ?? '') === 'M')>Maschio</option>
    </select>
    @error('sesso')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<div class="{{ $colonna }}">
    <label class="form-label" for="luogo_nascita">Luogo di nascita{{ $star('luogo_nascita') }}</label>
    <input type="text" class="form-control @error('luogo_nascita') is-invalid @enderror" id="luogo_nascita" name="luogo_nascita" maxlength="100"
           data-cf-campo="luogo_nascita" @required($req('luogo_nascita'))
           value="{{ old('luogo_nascita', $valori->luogo_nascita ?? '') }}" placeholder="Comune o Stato estero">
    @error('luogo_nascita')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<div class="col-md-1 col-4">
    <label class="form-label" for="provincia_nascita">Prov.{{ $star('provincia_nascita') }}</label>
    <input type="text" class="form-control text-uppercase @error('provincia_nascita') is-invalid @enderror" id="provincia_nascita" name="provincia_nascita" maxlength="2"
           data-cf-campo="provincia_nascita" @required($req('provincia_nascita'))
           value="{{ old('provincia_nascita', $valori->provincia_nascita ?? '') }}" title="Sigla della provincia, EE per l'estero">
    @error('provincia_nascita')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<input type="hidden" id="codice_catastale_nascita" name="codice_catastale_nascita" data-cf-campo="codice_catastale_nascita"
       value="{{ old('codice_catastale_nascita', $valori->codice_catastale_nascita ?? '') }}">
