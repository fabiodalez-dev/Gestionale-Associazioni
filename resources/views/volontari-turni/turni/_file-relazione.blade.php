{{-- Foto, PDF e tracce della relazione: $idCampo, $restano --}}
<div class="mb-3">
    <label class="form-label" for="{{ $idCampo }}">Foto, PDF o tracce GPX</label>
    <input type="file" class="form-control {{ $errors->has('file') || $errors->has('file.*') ? 'is-invalid' : '' }}" id="{{ $idCampo }}" name="file[]" accept=".jpg,.jpeg,.png,.webp,.pdf,.gpx" multiple aria-describedby="{{ $idCampo }}Aiuto">
    @foreach (array_merge($errors->get('file'), ...array_values($errors->get('file.*'))) as $errore)<div class="invalid-feedback">{{ $errore }}</div>@endforeach
    <div class="form-text" id="{{ $idCampo }}Aiuto">{{ $restano === 1 ? 'Ancora un file' : "Ancora {$restano} file" }}, di 10 MB al massimo. Dalle foto togliamo luogo e altri dati nascosti. Una traccia GPX invece dice dove sei passato e a che ora: se parte da casa tua, togli prima quel pezzo.</div>
</div>
