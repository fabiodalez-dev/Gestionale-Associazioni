{{--
    Modalità ASD/SSD (issue #83, fase 5): certificato medico e firma nei
    moduli pubblici (pre-iscrizione e iscrizione dal sito). Incluso solo se
    almeno uno dei due è richiesto (AllegatiIscrizione::modalita()); il
    modulo che lo include va inviato come multipart/form-data. La firma usa
    public/assets/js/firma-canvas.js.

    Parametri: $modalitaAllegati (firma, certificato), $testoFirma,
    $firmatarioPredefinito (facoltativo).

    Fase 8: la firma si può dare anche da tastiera, scrivendo il nome e
    spuntando "Firmo scrivendo il mio nome" (AllegatiIscrizione::CAMPO_DIGITATA).
--}}
@php
    $certificatoObbligatorio = $modalitaAllegati['certificato'] === \App\Settings\AsdSettings::MODULO_OBBLIGATORIA;
    $firmaObbligatoria = $modalitaAllegati['firma'] === \App\Settings\AsdSettings::MODULO_OBBLIGATORIA;
    $qualitaScelta = old('firma_in_qualita_di', \App\Models\FirmaModulo::IN_QUALITA_INTERESSATO);
@endphp

@if ($modalitaAllegati['certificato'] !== \App\Settings\AsdSettings::MODULO_NO)
    <div class="col-12">
        <fieldset class="border rounded p-3" data-certificato-modulo>
            <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">
                <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>{{ __('Certificato medico') }}
                @if ($certificatoObbligatorio)<span class="text-danger">*</span>@else<span class="text-muted fw-normal small">({{ __('facoltativo') }})</span>@endif
            </legend>
            <p class="form-text mt-0 mb-3">
                {{ __('PDF o foto (JPG, PNG, WebP), al massimo 10 MB. Vale per le attività sportive solo dopo il controllo della segreteria.') }}
            </p>
            <div class="row g-3">
                <div class="col-12">
                    <label for="campo-certificato_file" class="form-label">{{ __('File del certificato') }}</label>
                    <input type="file" name="certificato_file" id="campo-certificato_file"
                           accept="application/pdf,image/jpeg,image/png,image/webp"
                           class="form-control @error('certificato_file') is-invalid @enderror"
                           @required($certificatoObbligatorio)>
                    @error('certificato_file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label for="campo-certificato_sottotipo" class="form-label">{{ __('Tipo') }}</label>
                    <select name="certificato_sottotipo" id="campo-certificato_sottotipo"
                            class="form-select @error('certificato_sottotipo') is-invalid @enderror">
                        <option value="">—</option>
                        @foreach (\App\Models\DocumentoSocio::SOTTOTIPI_CERTIFICATO as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('certificato_sottotipo') === $valore)>{{ __($etichetta) }}</option>
                        @endforeach
                    </select>
                    @error('certificato_sottotipo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-6 col-md-4">
                    <label for="campo-certificato_rilascio" class="form-label">{{ __('Rilasciato il') }}</label>
                    <input type="date" name="certificato_rilascio" id="campo-certificato_rilascio" value="{{ old('certificato_rilascio') }}"
                           class="form-control @error('certificato_rilascio') is-invalid @enderror">
                    @error('certificato_rilascio')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-6 col-md-4">
                    <label for="campo-certificato_scadenza" class="form-label">{{ __('Scade il') }}</label>
                    <input type="date" name="certificato_scadenza" id="campo-certificato_scadenza" value="{{ old('certificato_scadenza') }}"
                           class="form-control @error('certificato_scadenza') is-invalid @enderror">
                    @error('certificato_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </fieldset>
    </div>
@endif

@if ($modalitaAllegati['firma'] !== \App\Settings\AsdSettings::MODULO_NO)
    <div class="col-12">
        <fieldset class="border rounded p-3" data-firma-modulo>
            <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">
                <i class="bi bi-pen me-1" aria-hidden="true"></i>{{ __('Firma') }}
                @if ($firmaObbligatoria)<span class="text-danger">*</span>@else<span class="text-muted fw-normal small">({{ __('facoltativa') }})</span>@endif
            </legend>
            <p class="small mb-3" id="testo-firma">{{ $testoFirma }}</p>
            <div class="row g-3">
                <div class="col-md-7">
                    <label for="campo-firma_nome" class="form-label">{{ __('Nome e cognome di chi firma') }}</label>
                    <input type="text" name="firma_nome" id="campo-firma_nome" maxlength="150" autocomplete="name"
                           value="{{ old('firma_nome', $firmatarioPredefinito ?? '') }}"
                           class="form-control @error('firma_nome') is-invalid @enderror">
                    @error('firma_nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5">
                    <div class="form-label" id="etichetta-firma-qualita">{{ __('Firmo come') }}</div>
                    <div role="radiogroup" aria-labelledby="etichetta-firma-qualita">
                        @foreach (\App\Models\FirmaModulo::IN_QUALITA_DI as $valore => $etichetta)
                            <div class="form-check form-check-inline">
                                <input class="form-check-input @error('firma_in_qualita_di') is-invalid @enderror" type="radio" name="firma_in_qualita_di"
                                       id="campo-firma-qualita-{{ $valore }}" value="{{ $valore }}" @checked($qualitaScelta === $valore)>
                                <label class="form-check-label" for="campo-firma-qualita-{{ $valore }}">{{ __($etichetta) }}</label>
                            </div>
                        @endforeach
                    </div>
                    @error('firma_in_qualita_di')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <div class="form-label" id="etichetta-firma">{{ __('Firma nel riquadro con il dito o con il mouse') }}</div>
                    <canvas class="firma-canvas d-block w-100 border rounded bg-white" height="180" style="height: 180px; touch-action: none;"
                            role="img" aria-labelledby="etichetta-firma" aria-describedby="testo-firma"
                            data-firma-canvas></canvas>
                    <input type="hidden" name="firma_png" value="" data-firma-valore>
                    <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
                        <span class="small text-muted" data-firma-stato aria-live="polite"
                              data-acquisita="{{ __('Firma acquisita.') }}" data-nessuna="{{ __('Nessuna firma.') }}" data-cambiato="{{ __('Lo schermo è cambiato: firma di nuovo.') }}">{{ __('Nessuna firma.') }}</span>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-firma-cancella>
                            <i class="bi bi-eraser me-1" aria-hidden="true"></i>{{ __('Cancella') }}
                        </button>
                    </div>
                    @error('firma_png')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    {{-- Fase 8: chi non può usare il riquadro (solo tastiera, lettore di schermo) firma con il nome --}}
                    <div class="form-check mt-2" data-firma-digitata>
                        <input class="form-check-input @error('firma_digitata') is-invalid @enderror" type="checkbox" name="firma_digitata" value="1" id="campo-firma_digitata"
                               aria-describedby="aiuto-firma_digitata" @checked(old('firma_digitata') === '1')>
                        <label class="form-check-label" for="campo-firma_digitata">{{ __('Firmo scrivendo il mio nome qui sopra, invece di firmare nel riquadro') }}</label>
                        <div class="form-text" id="aiuto-firma_digitata">{{ __('Vale come la firma disegnata: con il nome registriamo gli stessi dati. Se firmi anche nel riquadro vale il disegno.') }}</div>
                        @error('firma_digitata')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="form-text">
                        {{ __('Firma elettronica semplice: con l\'immagine registriamo data e ora, indirizzo IP, browser e un\'impronta del testo e dei dati che stai firmando.') }}
                    </div>
                </div>
            </div>
        </fieldset>
    </div>
@endif
