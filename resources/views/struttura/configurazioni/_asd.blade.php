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
            controllo del certificato al check-in, corsi con lezioni e carnet di ingressi e la sezione <strong>Sport</strong> nel menu.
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
                    <div class="form-text">Per una SSD, al primo salvataggio con la modalità attiva, si accendono anche l'IVA sulle categorie commerciali e la nota per la detrazione (riquadro "Ricevute e fisco"), se non sono già state impostate.</div>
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
                    <div class="form-text">Il valore più alto decide anche da quando un certificato risulta "in scadenza". 0 = il giorno della scadenza. Vuoto: nessun promemoria prima.</div>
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
                        Vale per scanner, kiosk degli eventi, presenze in sede e API con certificato scaduto o mancante. Per il biglietto di una prenotazione resta fuori solo il socio titolare e gli altri posti entrano; a chi non può vedere il socio lo scanner segnala solo un posto da verificare in segreteria, senza dire di chi né perché.
                        Chi non può vedere l'anagrafica del socio (es. addetto al check-in) riceve un rifiuto generico e non vede gli avvisi.
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_eta">Esenzione sotto i (anni)</label>
                    <input type="number" class="form-control @error('certificato_eta_esenzione') is-invalid @enderror" id="asd_eta" name="certificato_eta_esenzione" min="0" max="{{ \App\Settings\AsdSettings::ETA_ESENZIONE_MASSIMA }}"
                           value="{{ old('certificato_eta_esenzione', $asd->certificato_eta_esenzione) }}">
                    @error('certificato_eta_esenzione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Calcolata dalla data di nascita del socio, solo per l'attività non agonistica: chi ha un certificato agonistico non è esente. Al massimo 6 anni; 0 = nessuna esenzione.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_ambito">Il controllo vale</label>
                    <select class="form-select @error('certificato_blocco_ambito') is-invalid @enderror" id="asd_ambito" name="certificato_blocco_ambito">
                        @foreach (\App\Settings\AsdSettings::AMBITI_CERTIFICATO as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('certificato_blocco_ambito', $asd->certificato_blocco_ambito) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('certificato_blocco_ambito')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">"Solo alle lezioni": eventi normali e presenze in sede non controllano il certificato.</div>
                </div>
            </div>

            <h3 class="h6 mt-4">Moduli pubblici</h3>
            <p class="text-muted small mb-2">
                Nella pre-iscrizione e nell'iscrizione dal sito si può chiedere il certificato medico e una firma tracciata con il dito o il mouse.
                Il certificato caricato così resta "da verificare" e non vale al check-in finché qualcuno non lo segna come verificato
                (pagina Certificati medici o Richieste iscrizione).
            </p>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="asd_certificato_modulo">Certificato medico</label>
                    <select class="form-select @error('certificato_modulo') is-invalid @enderror" id="asd_certificato_modulo" name="certificato_modulo">
                        @foreach (\App\Settings\AsdSettings::MODALITA_MODULO as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('certificato_modulo', $asd->certificato_modulo) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('certificato_modulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">PDF o foto (JPG, PNG, WebP) fino a 10 MB, con tipo e scadenza.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_firma_modulo">Firma</label>
                    <select class="form-select @error('firma_modulo') is-invalid @enderror" id="asd_firma_modulo" name="firma_modulo">
                        @foreach (\App\Settings\AsdSettings::MODALITA_MODULO as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('firma_modulo', $asd->firma_modulo) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('firma_modulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" data-avviso-firma-semplice>
                        È una firma elettronica semplice, non una firma qualificata o digitale: oltre all'immagine registriamo nome di chi firma
                        e in che veste (interessato o genitore/tutore), data e ora, indirizzo IP, browser e l'impronta SHA-256 del testo e dei dati firmati.
                        Valutate con il consulente se basta per i vostri moduli.
                    </div>
                </div>
            </div>

            <div class="row g-3 mt-1">
                <div class="col-md-6">
                    <label class="form-label" for="asd_familiari_modulo">Familiari nell'iscrizione dal sito</label>
                    <input type="number" class="form-control @error('familiari_modulo') is-invalid @enderror" id="asd_familiari_modulo" name="familiari_modulo"
                           min="0" max="{{ \App\Settings\AsdSettings::FAMILIARI_MASSIMI }}" value="{{ old('familiari_modulo', $asd->familiari_modulo) }}" aria-describedby="asd_familiari_aiuto">
                    @error('familiari_modulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="asd_familiari_aiuto">
                        Quanti familiari (figli, fratelli, genitori) si possono iscrivere con lo stesso modulo, al massimo {{ \App\Settings\AsdSettings::FAMILIARI_MASSIMI }};
                        0 = una persona per modulo. Ogni familiare diventa una richiesta da approvare, nello stesso nucleo familiare; per i minorenni il tutore è chi compila.
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_cf_tutore_modulo">Codice fiscale del tutore</label>
                    <select class="form-select @error('cf_tutore_modulo') is-invalid @enderror" id="asd_cf_tutore_modulo" name="cf_tutore_modulo" aria-describedby="asd_cf_tutore_aiuto">
                        @foreach (\App\Settings\AsdSettings::MODALITA_MODULO as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('cf_tutore_modulo', $asd->cf_tutore_modulo) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('cf_tutore_modulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="asd_cf_tutore_aiuto">Nell'iscrizione dal sito, nei dati del tutore di chi è minorenne: va sulle ricevute intestate a chi paga.</div>
                </div>
            </div>

            <h3 class="h6 mt-4">Corsi e carnet</h3>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="asd_carnet">Lezione senza ingressi</label>
                    <select class="form-select @error('carnet_senza_ingressi') is-invalid @enderror" id="asd_carnet" name="carnet_senza_ingressi">
                        @foreach (\App\Settings\AsdSettings::MODALITA_CARNET as $valore => $etichetta)
                            <option value="{{ $valore }}" @selected(old('carnet_senza_ingressi', $asd->carnet_senza_ingressi) === $valore)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                    @error('carnet_senza_ingressi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">
                        Il check-in a una lezione scala un ingresso dal carnet, una volta per lezione. Vale per chi non è iscritto al corso
                        con un abbonamento a periodo e non ha ingressi su un carnet valido.
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-check form-switch mt-md-4">
                        <input type="hidden" name="carnet_scala_al_kiosk" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="asd_kiosk" name="carnet_scala_al_kiosk" value="1" @checked(old('carnet_scala_al_kiosk', $asd->carnet_scala_al_kiosk))>
                        <label class="form-check-label" for="asd_kiosk">Scala un ingresso anche alle presenze in sede</label>
                    </div>
                    <div class="form-text">
                        Ogni ingresso registrato dal kiosk delle presenze in sede scala un ingresso da un carnet valido per tutti i corsi.
                        L'ingresso non viene mai rifiutato.
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_soglia_carnet">Carnet in esaurimento con al massimo (ingressi)</label>
                    <input type="number" class="form-control @error('carnet_soglia_avviso') is-invalid @enderror" id="asd_soglia_carnet" name="carnet_soglia_avviso" min="0" max="100"
                           value="{{ old('carnet_soglia_avviso', $asd->carnet_soglia_avviso) }}">
                    @error('carnet_soglia_avviso')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Per il riquadro "Carnet in esaurimento" della dashboard.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="asd_giorni_carnet">Carnet in esaurimento se scadono entro (giorni)</label>
                    <input type="number" class="form-control @error('carnet_giorni_scadenza') is-invalid @enderror" id="asd_giorni_carnet" name="carnet_giorni_scadenza" min="0" max="{{ \App\Settings\AsdSettings::CARNET_GIORNI_SCADENZA_MASSIMI }}"
                           value="{{ old('carnet_giorni_scadenza', $asd->carnet_giorni_scadenza) }}">
                    @error('carnet_giorni_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">0 = la scadenza non conta, solo gli ingressi residui. Chi ha già rinnovato con un altro carnet valido non compare.</div>
                </div>
            </div>

            <h3 class="h6 mt-4">Compensi degli istruttori</h3>
            <p class="text-muted small mb-2">
                Soglie annuali con cui confrontare i compensi pagati a ciascun istruttore nell'anno solare (riepilogo dei compensi).
                Proposte di partenza: 5.000 € (contributi previdenziali) e 15.000 € (fiscale), come indicato dalla Riforma dello Sport
                al momento della scrittura. Fatele verificare al consulente e aggiornatele quando cambiano le norme.
                Svuotate le righe che non servono: senza soglie il riepilogo non mostra avvisi.
            </p>
            <div class="row g-2" data-soglie-compensi>
                @foreach (range(0, min(\App\Settings\AsdSettings::MASSIMO_SOGLIE_COMPENSI, max(2, count($asd->compensi_soglie) + 1)) - 1) as $i)
                    <div class="col-md-8">
                        <label class="form-label {{ $i > 0 ? 'visually-hidden' : '' }}" for="asd_soglia_{{ $i }}_etichetta">Nome della soglia</label>
                        <input type="text" class="form-control @error('compensi_soglie.'.$i.'.etichetta') is-invalid @enderror" id="asd_soglia_{{ $i }}_etichetta"
                               name="compensi_soglie[{{ $i }}][etichetta]" maxlength="80" autocomplete="off"
                               value="{{ old('compensi_soglie.'.$i.'.etichetta', $asd->compensi_soglie[$i]['etichetta'] ?? '') }}">
                        @error('compensi_soglie.'.$i.'.etichetta')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label {{ $i > 0 ? 'visually-hidden' : '' }}" for="asd_soglia_{{ $i }}_importo">Importo annuo (€)</label>
                        <input type="number" class="form-control @error('compensi_soglie.'.$i.'.importo') is-invalid @enderror" id="asd_soglia_{{ $i }}_importo"
                               name="compensi_soglie[{{ $i }}][importo]" min="0.01" step="0.01" inputmode="decimal"
                               value="{{ old('compensi_soglie.'.$i.'.importo', $asd->compensi_soglie[$i]['importo'] ?? '') }}">
                        @error('compensi_soglie.'.$i.'.importo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                @endforeach
            </div>
            <div class="form-text">Al massimo {{ \App\Settings\AsdSettings::MASSIMO_SOGLIE_COMPENSI }} soglie; dopo il salvataggio compare una riga vuota per aggiungerne un'altra.</div>
            <div class="row g-3 mt-1">
                <div class="col-md-6">
                    <label class="form-label" for="asd_percentuale_compensi">Avvisa da (% della soglia)</label>
                    <input type="number" class="form-control @error('compensi_percentuale_avviso') is-invalid @enderror" id="asd_percentuale_compensi" name="compensi_percentuale_avviso" min="1" max="100"
                           value="{{ old('compensi_percentuale_avviso', $asd->compensi_percentuale_avviso) }}">
                    @error('compensi_percentuale_avviso')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Il riepilogo segna la soglia come "vicina" quando il pagato dell'anno arriva a questa percentuale.</div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary mt-4"><i class="bi bi-save me-1"></i>Salva</button>
        </form>

        @include('struttura.configurazioni._avviso-stagione')
    </div>
</div>

{{-- Le rotte del fisco sono dietro il middleware 'asd': il form compare solo a modalità attiva --}}
@if ($asd->attiva)
    @include('struttura.configurazioni._asd-fisco', ['associazione' => $associazione])
@endif

@include('asd.affiliazioni._config', ['associazione' => $associazione])
