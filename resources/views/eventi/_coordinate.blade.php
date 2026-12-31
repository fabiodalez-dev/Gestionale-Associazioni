{{-- Coordinate del punto di ritrovo: $evento (o un turno) può essere null --}}
<div class="mb-3">
    <div class="row g-2">
        <div class="col-6"><label for="latitudine" class="form-label">Latitudine del ritrovo</label><input type="text" inputmode="text" class="form-control @error('latitudine') is-invalid @enderror" id="latitudine" name="latitudine" value="{{ old('latitudine', $evento?->latitudine) }}" maxlength="50" placeholder="45.464200">@error('latitudine')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-6"><label for="longitudine" class="form-label">Longitudine</label><input type="text" inputmode="text" class="form-control @error('longitudine') is-invalid @enderror" id="longitudine" name="longitudine" value="{{ old('longitudine', $evento?->longitudine) }}" maxlength="50" placeholder="9.190000">@error('longitudine')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
    </div>
    <div class="form-text">{{ $aiutoCoordinate ?? "Facoltative: nella pagina dell'evento diventano un link alla mappa. Se una mappa ti dà le due coordinate insieme, incollale nella prima casella." }}</div>
</div>
