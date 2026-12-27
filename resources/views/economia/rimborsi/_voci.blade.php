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
@if ($chilometri->chilometriAttivi())
    @for ($i = 0; $i < 3; $i++)
        <fieldset class="border rounded p-2 mb-2">
            <legend class="small text-muted mb-1">Viaggio {{ $i + 1 }} con il proprio mezzo ({{ number_format($chilometri->tariffa_km, 4, ',', '') }} € al km)</legend>
            <div class="row g-2">
                <div class="col-6 col-md-3"><label class="form-label small" for="k{{ $i }}d">Data</label><input type="date" class="form-control" id="k{{ $i }}d" name="viaggi[{{ $i }}][data]" value="{{ old("viaggi.$i.data") }}"></div>
                <div class="col-6 col-md-2"><label class="form-label small" for="k{{ $i }}k">Chilometri</label><input type="number" step="0.1" min="0.1" max="9999" inputmode="decimal" class="form-control" id="k{{ $i }}k" name="viaggi[{{ $i }}][km]" value="{{ old("viaggi.$i.km") }}"></div>
                <div class="col-md-4"><label class="form-label small" for="k{{ $i }}t">Da dove, a dove e perché</label><input type="text" class="form-control" id="k{{ $i }}t" name="viaggi[{{ $i }}][descrizione]" maxlength="200" value="{{ old("viaggi.$i.descrizione") }}"></div>
                <div class="col-md-3"><label class="form-label small" for="k{{ $i }}v">Veicolo (facoltativo)</label><input type="text" class="form-control" id="k{{ $i }}v" name="viaggi[{{ $i }}][veicolo]" maxlength="80" value="{{ old("viaggi.$i.veicolo") }}"></div>
                <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="k{{ $i }}a" name="viaggi[{{ $i }}][autocertificata]" value="1" @checked(old("viaggi.$i.autocertificata"))><label class="form-check-label" for="k{{ $i }}a">Senza documento, {{ $autocertifica ?? 'la autocertifico' }}</label></div></div>
            </div>
        </fieldset>
    @endfor
    <p class="form-text">L'importo lo calcola il gestionale. Allega un documento del viaggio, per esempio il foglio firmato con data, tratta e chilometri: senza, il viaggio conta nei limiti dell'autocertificazione.</p>
@endif
