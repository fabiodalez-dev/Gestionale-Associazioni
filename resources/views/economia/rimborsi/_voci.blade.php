{{-- Righe delle spese: area soci e segreteria. Quelle lasciate vuote non contano. --}}
@for ($i = 0; $i < 5; $i++)
    <fieldset class="border rounded p-2 mb-2">
        <legend class="small text-muted mb-1">Spesa {{ $i + 1 }}</legend>
        <div class="row g-2">
            <div class="col-6 col-md-3"><label class="form-label small" for="v{{ $i }}d">Data</label><input type="date" class="form-control" id="v{{ $i }}d" name="voci[{{ $i }}][data]" value="{{ old("voci.$i.data") }}"></div>
            <div class="col-6 col-md-3"><label class="form-label small" for="v{{ $i }}i">Importo</label><input type="number" step="0.01" min="0.01" class="form-control" id="v{{ $i }}i" name="voci[{{ $i }}][importo]" value="{{ old("voci.$i.importo") }}"></div>
            <div class="col-md-6"><label class="form-label small" for="v{{ $i }}t">Che cosa</label><input type="text" class="form-control" id="v{{ $i }}t" name="voci[{{ $i }}][descrizione]" maxlength="200" value="{{ old("voci.$i.descrizione") }}"></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="v{{ $i }}a" name="voci[{{ $i }}][autocertificata]" value="1" @checked(old("voci.$i.autocertificata"))><label class="form-check-label" for="v{{ $i }}a">Senza giustificativo, {{ $autocertifica ?? 'la autocertifico' }}</label></div></div>
        </div>
    </fieldset>
@endfor
