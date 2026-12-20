@php($asd = $associazione->asd())
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-trophy me-2"></i>Modalità ASD/SSD</span>
        @if ($asd->attiva)
            <span class="badge bg-success">Attiva</span>
        @else
            <span class="badge bg-secondary">Spenta</span>
        @endif
    </div>
    <div class="card-body">
        <p class="text-muted">
            Funzioni per associazioni e società sportive dilettantistiche: certificati medici con scadenze e promemoria,
            controllo del certificato al check-in e la sezione <strong>Sport</strong> nel menu.
            Spenta, il gestionale funziona come prima e i dati già inseriti restano.
        </p>

        <form method="POST" action="{{ route('configurazioni.asd') }}">
            @csrf
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="attiva" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="asd_attiva" name="attiva" value="1" @checked(old('attiva', $asd->attiva))>
                <label class="form-check-label" for="asd_attiva">Attiva la modalità ASD/SSD</label>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label" for="asd_tipo_ente">Tipo di ente</label>
                    <select class="form-select @error('tipo_ente') is-invalid @enderror" id="asd_tipo_ente" name="tipo_ente">
                        @foreach (\App\Settings\AsdSettings::TIPI_ENTE as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('tipo_ente', $asd->tipo_ente) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('tipo_ente')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>

            <h3 class="h6">Stagione sportiva</h3>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label" for="asd_mese_stagione">La stagione comincia il 1°</label>
                    <select class="form-select @error('mese_inizio_stagione') is-invalid @enderror" id="asd_mese_stagione" name="mese_inizio_stagione">
                        @foreach (\App\Settings\AsdSettings::MESI as $numero => $mese)
                            <option value="{{ $numero }}" @selected((int) old('mese_inizio_stagione', $asd->mese_inizio_stagione) === $numero)>{{ $mese }}</option>
                        @endforeach
                    </select>
                    @error('mese_inizio_stagione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <div class="form-text mt-md-4">
                        @if ($associazione->tesseramento()->tipo_scadenza_default === \App\Models\Tessera::TIPO_SCADENZA_STAGIONE && ! $asd->attiva)
                            Il tipo scadenza "Stagione sportiva" resta salvato, ma finché la modalità è spenta tessere e quote seguono l'anno solare.
                        @elseif ($associazione->tesseramento()->tipo_scadenza_default === \App\Models\Tessera::TIPO_SCADENZA_STAGIONE)
                            Tessere e quote seguono la stagione: l'anno della tessera è quello in cui comincia la stagione.
                        @else
                            Conta solo con il tipo scadenza "Stagione sportiva", da scegliere nella sezione
                            <a href="{{ route('configurazioni.index', ['section' => 'tesseramento']) }}">Tesseramento</a>.
                        @endif
                    </div>
                </div>
            </div>

            <h3 class="h6">Certificati medici</h3>
            <p class="text-muted small">
                Il certificato si carica come documento del socio di tipo "Certificato medico", con sottotipo e scadenza.
                Vale quello con la scadenza più lontana.
            </p>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="asd_prima">Promemoria prima della scadenza (giorni)</label>
                    <input type="text" class="form-control @error('certificati_promemoria_prima') is-invalid @enderror" id="asd_prima" name="certificati_promemoria_prima"
                           value="{{ old('certificati_promemoria_prima', implode(', ', $asd->certificati_promemoria_prima)) }}" placeholder="30, 7" inputmode="numeric" autocomplete="off">
                    @error('certificati_promemoria_prima')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Il valore più alto decide anche da quando un certificato risulta "in scadenza". Vuoto: nessun promemoria prima.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_dopo">Promemoria dopo la scadenza (giorni)</label>
                    <input type="text" class="form-control @error('certificati_promemoria_dopo') is-invalid @enderror" id="asd_dopo" name="certificati_promemoria_dopo"
                           value="{{ old('certificati_promemoria_dopo', implode(', ', $asd->certificati_promemoria_dopo)) }}" placeholder="1" inputmode="numeric" autocomplete="off">
                    @error('certificati_promemoria_dopo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Vuoto: nessun promemoria dopo la scadenza.</div>
                </div>
                <div class="col-12">
                    <div class="form-text mt-0">
                        L'email parte ogni mattina al socio e, per i minorenni, anche al tutore (non a chi ha chiesto di non ricevere email);
                        gli amministratori ricevono un riepilogo nei giorni in cui parte almeno un promemoria.
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_checkin">Controllo al check-in</label>
                    <select class="form-select @error('certificato_blocco_checkin') is-invalid @enderror" id="asd_checkin" name="certificato_blocco_checkin">
                        @foreach (\App\Settings\AsdSettings::MODALITA_CHECKIN as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('certificato_blocco_checkin', $asd->certificato_blocco_checkin) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('certificato_blocco_checkin')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">
                        Vale per scanner, kiosk degli eventi, presenze in sede e API con certificato scaduto o mancante.
                        Chi non può vedere l'anagrafica del socio (es. addetto al check-in) riceve un rifiuto generico e non vede gli avvisi.
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_eta">Esenzione sotto i (anni)</label>
                    <input type="number" class="form-control @error('certificato_eta_esenzione') is-invalid @enderror" id="asd_eta" name="certificato_eta_esenzione" min="0" max="18"
                           value="{{ old('certificato_eta_esenzione', $asd->certificato_eta_esenzione) }}">
                    @error('certificato_eta_esenzione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Calcolata dalla data di nascita del socio. 0 = nessuna esenzione.</div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary mt-4"><i class="bi bi-save me-1"></i>Salva</button>
        </form>

        @include('struttura.configurazioni._avviso-stagione')
    </div>
</div>

@include('asd.affiliazioni._config', ['associazione' => $associazione])
