{{--
    Modalità ASD/SSD (issue #83, fase 8): familiari iscritti con lo stesso
    modulo di iscrizione dal sito. Un riquadro per familiare (fino a
    $massimo), chiuso finché non lo si apre: senza JavaScript, i riquadri
    lasciati vuoti non contano (IscrizioneSocioRequest). Il certificato del
    familiare compare se il modulo chiede il certificato.

    Parametri: $massimo, $modalitaAllegati; dalla pagina $cfTutore e
    $associazione.
--}}
@php
    $certificatoFamiliari = ($modalitaAllegati['certificato'] ?? 'no') !== \App\Settings\AsdSettings::MODULO_NO;
    $certificatoObbligatorio = ($modalitaAllegati['certificato'] ?? 'no') === \App\Settings\AsdSettings::MODULO_OBBLIGATORIA;
@endphp
<div class="col-12" data-familiari-modulo>
    <fieldset class="border rounded p-3">
        <legend class="fs-6 fw-semibold float-none w-auto px-1 mb-1">
            <i class="bi bi-people me-1" aria-hidden="true"></i>{{ __('Iscrivi anche dei familiari') }} <span class="text-muted fw-normal small">({{ __('facoltativo') }})</span>
        </legend>
        <p class="form-text mt-0 mb-3">
            {{ __('Figli, fratelli o altri familiari, al massimo :massimo: ognuno riceve la sua richiesta di iscrizione e tutti finiscono nello stesso nucleo familiare. Per i minorenni il tutore sei tu (o il tutore indicato sopra) e la tua firma vale anche per loro. Ogni familiare ha bisogno di un\'email sua.', ['massimo' => $massimo]) }}
            @if (($cfTutore ?? \App\Settings\AsdSettings::MODULO_NO) === \App\Settings\AsdSettings::MODULO_OBBLIGATORIA)
                {{ __('Per i minorenni serve anche il codice fiscale del tutore: il tuo, o quello del tuo tutore se sei minorenne.') }}
            @endif
        </p>
        @error('familiari')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror

        @for ($i = 0; $i < $massimo; $i++)
            @php
                $chiave = 'familiari.'.$i;
                $aperto = filled(old($chiave.'.nome')) || filled(old($chiave.'.cognome')) || filled(old($chiave.'.email')) || $errors->has($chiave.'.*');
            @endphp
            <details class="border rounded mb-2" data-familiare="{{ $i }}" @if ($aperto) open @endif>
                <summary class="px-3 py-2 fw-semibold">{{ __('Familiare :i', ['i' => $i + 1]) }}</summary>
                <div class="row g-3 px-3 pb-3">
                    <div class="col-md-6">
                        <label for="familiare-{{ $i }}-nome" class="form-label">{{ __('Nome') }}</label>
                        <input type="text" name="familiari[{{ $i }}][nome]" id="familiare-{{ $i }}-nome" maxlength="100" value="{{ old($chiave.'.nome') }}"
                               class="form-control @error($chiave.'.nome') is-invalid @enderror">
                        @error($chiave.'.nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="familiare-{{ $i }}-cognome" class="form-label">{{ __('Cognome') }}</label>
                        <input type="text" name="familiari[{{ $i }}][cognome]" id="familiare-{{ $i }}-cognome" maxlength="100" value="{{ old($chiave.'.cognome') }}"
                               class="form-control @error($chiave.'.cognome') is-invalid @enderror">
                        @error($chiave.'.cognome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="familiare-{{ $i }}-email" class="form-label">{{ __('Email') }}</label>
                        <input type="email" name="familiari[{{ $i }}][email]" id="familiare-{{ $i }}-email" maxlength="255" value="{{ old($chiave.'.email') }}"
                               class="form-control @error($chiave.'.email') is-invalid @enderror">
                        @error($chiave.'.email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="familiare-{{ $i }}-nascita" class="form-label">{{ __('Data di nascita') }}</label>
                        <input type="date" name="familiari[{{ $i }}][data_nascita]" id="familiare-{{ $i }}-nascita" max="{{ \App\Support\OraItaliana::giorno()->subDay()->toDateString() }}" value="{{ old($chiave.'.data_nascita') }}"
                               class="form-control @error($chiave.'.data_nascita') is-invalid @enderror">
                        @error($chiave.'.data_nascita')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="familiare-{{ $i }}-cf" class="form-label">{{ __('Codice fiscale') }} <span class="text-muted small">({{ __('facoltativo') }})</span></label>
                        <input type="text" name="familiari[{{ $i }}][codice_fiscale]" id="familiare-{{ $i }}-cf" maxlength="16" autocomplete="off" style="text-transform: uppercase;" value="{{ old($chiave.'.codice_fiscale') }}"
                               class="form-control @error($chiave.'.codice_fiscale') is-invalid @enderror">
                        @error($chiave.'.codice_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @if ($certificatoFamiliari)
                        <div class="col-12">
                            <div class="small fw-semibold mb-1">
                                <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>{{ __('Certificato medico del familiare') }}
                                @if ($certificatoObbligatorio)<span class="text-danger">*</span>@else<span class="text-muted fw-normal">({{ __('facoltativo') }})</span>@endif
                            </div>
                            <div class="row g-2">
                                <div class="col-12">
                                    <label for="familiare-{{ $i }}-certificato" class="form-label visually-hidden">{{ __('File del certificato del familiare :i', ['i' => $i + 1]) }}</label>
                                    <input type="file" name="familiari[{{ $i }}][certificato_file]" id="familiare-{{ $i }}-certificato" accept="application/pdf,image/jpeg,image/png,image/webp"
                                           class="form-control @error($chiave.'.certificato_file') is-invalid @enderror">
                                    @error($chiave.'.certificato_file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-md-4">
                                    <label for="familiare-{{ $i }}-sottotipo" class="form-label small">{{ __('Tipo') }}</label>
                                    <select name="familiari[{{ $i }}][certificato_sottotipo]" id="familiare-{{ $i }}-sottotipo" class="form-select form-select-sm @error($chiave.'.certificato_sottotipo') is-invalid @enderror">
                                        <option value="">—</option>
                                        @foreach (\App\Models\DocumentoSocio::SOTTOTIPI_CERTIFICATO as $valore => $etichetta)
                                            <option value="{{ $valore }}" @selected(old($chiave.'.certificato_sottotipo') === $valore)>{{ __($etichetta) }}</option>
                                        @endforeach
                                    </select>
                                    @error($chiave.'.certificato_sottotipo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-6 col-md-4">
                                    <label for="familiare-{{ $i }}-rilascio" class="form-label small">{{ __('Rilasciato il') }}</label>
                                    <input type="date" name="familiari[{{ $i }}][certificato_rilascio]" id="familiare-{{ $i }}-rilascio" value="{{ old($chiave.'.certificato_rilascio') }}"
                                           class="form-control form-control-sm @error($chiave.'.certificato_rilascio') is-invalid @enderror">
                                    @error($chiave.'.certificato_rilascio')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-6 col-md-4">
                                    <label for="familiare-{{ $i }}-scadenza" class="form-label small">{{ __('Scade il') }}</label>
                                    <input type="date" name="familiari[{{ $i }}][certificato_scadenza]" id="familiare-{{ $i }}-scadenza" value="{{ old($chiave.'.certificato_scadenza') }}"
                                           class="form-control form-control-sm @error($chiave.'.certificato_scadenza') is-invalid @enderror">
                                    @error($chiave.'.certificato_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </details>
        @endfor

        <div class="form-check mt-2">
            <input type="checkbox" name="privacy_familiari" id="campo-privacy-familiari" value="1"
                   class="form-check-input @error('privacy_familiari') is-invalid @enderror" @checked(old('privacy_familiari'))
                   aria-describedby="aiuto-privacy-familiari">
            <label for="campo-privacy-familiari" class="form-check-label">
                {{ __('Come genitore o tutore, ho letto l\'') }}<a href="{{ app(\App\Services\Moduli\DocumentiModulo::class)->linkInformativa($associazione) }}" target="_blank" rel="noopener">{{ __('informativa sulla privacy') }}</a> {{ __('anche per i familiari minorenni che iscrivo') }}
            </label>
            <div id="aiuto-privacy-familiari" class="form-text">{{ __('Serve solo se iscrivi un familiare minorenne; i maggiorenni la leggono per conto loro.') }}</div>
            @error('privacy_familiari')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        </div>
    </fieldset>
</div>
