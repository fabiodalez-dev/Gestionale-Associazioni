{{--
    Certificato medico e firma nel modulo di iscrizione (issue #104), secondo
    Configurazioni › Moduli pubblici (AllegatiIscrizione::modalita()). Il
    modulo che lo include va inviato come multipart/form-data; la firma usa
    public/assets/js/firma-canvas.js (niente script inline: CSP con nonce).

    Parametri: $allegati (certificato, firma).
--}}
@php
    use App\Models\DocumentoSocio;
    use App\Settings\ModuliSettings;

    $certificatoObbligatorio = $allegati['certificato'] === ModuliSettings::ALLEGATO_OBBLIGATORIO;
@endphp

@if ($allegati['certificato'] !== ModuliSettings::ALLEGATO_NO)
    <div class="col-12">
        <fieldset class="border rounded p-3" data-certificato-modulo>
            <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">
                <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>Certificato medico
                @if ($certificatoObbligatorio)<span class="text-danger">*</span>@else<span class="text-muted fw-normal small">(facoltativo)</span>@endif
            </legend>
            <p class="form-text mt-0 mb-3">
                PDF o foto (JPG o PNG), al massimo 10 MB. La segreteria lo controlla prima di registrarlo.
                @if ($errors->any()) <strong>Dopo un errore il file va selezionato di nuovo.</strong>@endif
            </p>
            <div class="row g-3">
                <div class="col-12">
                    <label for="campo-certificato" class="form-label">File del certificato</label>
                    <input type="file" name="certificato" id="campo-certificato"
                           accept="application/pdf,image/jpeg,image/png"
                           class="form-control @error('certificato') is-invalid @enderror"
                           @required($certificatoObbligatorio)>
                    @error('certificato')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="campo-certificato_tipo" class="form-label">Tipo di certificato</label>
                    <select name="certificato_tipo" id="campo-certificato_tipo"
                            class="form-select @error('certificato_tipo') is-invalid @enderror">
                        @foreach (DocumentoSocio::TIPI_CERTIFICATO_MEDICO as $tipo)
                            <option value="{{ $tipo }}" @selected(old('certificato_tipo') === $tipo)>{{ DocumentoSocio::TIPI_DOCUMENTO[$tipo] ?? $tipo }}</option>
                        @endforeach
                    </select>
                    @error('certificato_tipo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="campo-certificato_scadenza" class="form-label">Scade il</label>
                    <input type="date" name="certificato_scadenza" id="campo-certificato_scadenza"
                           value="{{ old('certificato_scadenza') }}" min="{{ now()->toDateString() }}"
                           class="form-control @error('certificato_scadenza') is-invalid @enderror">
                    @error('certificato_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </fieldset>
    </div>
@endif

@if ($allegati['firma'] !== ModuliSettings::ALLEGATO_NO)
    <div class="col-12">
        <fieldset class="border rounded p-3" data-firma-modulo>
            <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">
                <i class="bi bi-pen me-1" aria-hidden="true"></i>Firma <span class="text-danger">*</span>
            </legend>
            <p class="small mb-2" id="firma-istruzioni">
                Firma nel riquadro con il dito, la penna o il mouse. Con la firma confermi che i dati del modulo sono veritieri e chiedi l'iscrizione a {{ $associazione->nome }}.
            </p>
            <canvas class="d-block w-100 border rounded bg-white" height="180" style="height: 180px; touch-action: none; cursor: crosshair;"
                    role="img" aria-label="Riquadro della firma" aria-describedby="firma-istruzioni"
                    data-firma-canvas></canvas>
            <input type="hidden" name="firma" value="" data-firma-valore>
            <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
                <span class="small text-muted" data-firma-stato role="status" aria-live="polite">Nessuna firma.</span>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-firma-cancella>
                    <i class="bi bi-eraser me-1" aria-hidden="true"></i>Cancella la firma
                </button>
            </div>
            @error('firma')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            <div class="form-text">
                Con l'immagine della firma registriamo data e ora dell'invio. Se non riesci a firmare a schermo, contatta l'associazione.
            </div>
        </fieldset>
    </div>
@endif
