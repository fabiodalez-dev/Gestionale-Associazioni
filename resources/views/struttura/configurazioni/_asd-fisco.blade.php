{{-- Impostazioni fiscali della modalità ASD/SSD (issue #83, fase 6): AsdFiscoSettings e natura delle categorie di prima nota --}}
@php
    $fisco = $associazione->asdFisco();
    $categorieMovimento = \App\Models\CategoriaMovimento::query()->where('associazione_id', $associazione->id)->orderBy('tipo')->orderBy('nome')->get();
    // Dopo un errore di questo modulo le caselle tutte deselezionate non
    // arrivano nell'old input: vuoto, non i valori salvati (che un secondo
    // invio risalverebbe)
    $erroreFisco = old('_form') === 'asd-fisco';
    $categorieScelte = $erroreFisco ? old('detrazione_categorie', []) : $fisco->detrazione_categorie;
    $metodiEsclusi = $erroreFisco ? old('detrazione_metodi_esclusi', []) : $fisco->detrazione_metodi_esclusi;
@endphp
<div class="card mt-4" data-sezione="asd-fisco">
    <div class="card-header"><i class="bi bi-receipt me-2"></i>Ricevute e fisco</div>
    <div class="card-body">
        <div class="alert alert-warning small" data-avviso-consulente>
            <i class="bi bi-exclamation-triangle me-1"></i>
            <strong>Da far verificare al consulente.</strong>
            Il gestionale non contiene testi di legge né decide cosa è detraibile o commerciale: i testi li scrivete voi
            e vengono stampati così come sono. Valgono per le ricevute emesse da ora; quelle già emesse non cambiano.
        </div>

        <form method="POST" action="{{ route('configurazioni.asd.fisco') }}">
            @csrf
            <input type="hidden" name="_form" value="asd-fisco">
            <h3 class="h6">Nota per la detrazione delle spese sportive</h3>
            <div class="form-check form-switch mb-2">
                <input type="hidden" name="detrazione_attiva" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="fisco_detrazione" name="detrazione_attiva" value="1" @checked(old('detrazione_attiva', $fisco->detrazione_attiva))>
                <label class="form-check-label" for="fisco_detrazione">Stampa la nota sulle ricevute che rispettano le condizioni</label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="fisco_testo">Testo della nota</label>
                <textarea class="form-control @error('detrazione_testo') is-invalid @enderror" id="fisco_testo" name="detrazione_testo" rows="4" maxlength="{{ \App\Settings\AsdFiscoSettings::LUNGHEZZA_MASSIMA_TESTO }}">{{ old('detrazione_testo', $fisco->detrazione_testo) }}</textarea>
                @error('detrazione_testo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">
                    Testo proposto con i dati chiesti dal DM 28/03/2007 (art. 15, comma 1, lettera i-quinquies del TUIR): verificatelo con il consulente. Lasciato vuoto torna quello proposto.
                    Se il testo usa un codice fiscale che manca, la ricevuta si scarica solo dopo averlo inserito nella scheda (o senza la nota). Segnaposto:
                    @foreach (\App\Settings\AsdFiscoSettings::SEGNAPOSTO as $segnaposto => $descrizione)
                        <code>{{ $segnaposto }}</code> {{ $descrizione }}@if (! $loop->last); @endif
                    @endforeach
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="fisco_attivita">Attività sportiva</label>
                <input type="text" class="form-control @error('detrazione_attivita') is-invalid @enderror" id="fisco_attivita" name="detrazione_attivita" maxlength="{{ \App\Settings\AsdFiscoSettings::LUNGHEZZA_MASSIMA_ATTIVITA }}" value="{{ old('detrazione_attivita', $fisco->detrazione_attivita) }}">
                @error('detrazione_attivita')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Per <code>{attivita}</code>: si usano le discipline dei tesseramenti sportivi del socio nella stagione della quota; senza, questa.</div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-3">
                    <label class="form-label" for="fisco_eta_min">Età del socio da (anni)</label>
                    <input type="number" class="form-control @error('detrazione_eta_min') is-invalid @enderror" id="fisco_eta_min" name="detrazione_eta_min" min="0" max="120" value="{{ old('detrazione_eta_min', $fisco->detrazione_eta_min) }}">
                    @error('detrazione_eta_min')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="fisco_eta_max">a (anni)</label>
                    <input type="number" class="form-control @error('detrazione_eta_max') is-invalid @enderror" id="fisco_eta_max" name="detrazione_eta_max" min="0" max="120" value="{{ old('detrazione_eta_max', $fisco->detrazione_eta_max) }}">
                    @error('detrazione_eta_max')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <div class="form-text mt-md-4">Anno del pagamento meno anno di nascita (circolare AdE 34/E/2008: basta avere l'età per una parte dell'anno, quindi entra anche chi compie un anno più del massimo nell'anno del pagamento, es. 19 con massimo 18); senza data di nascita la nota non si stampa.</div>
                </div>
                <div class="col-md-6">
                    <span class="form-label d-block">Per le quote di</span>
                    @foreach (\App\Models\Quota::CATEGORIE as $valore => $etichetta)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="fisco_cat_{{ $valore }}" name="detrazione_categorie[]" value="{{ $valore }}" @checked(in_array($valore, (array) $categorieScelte, true))>
                            <label class="form-check-label" for="fisco_cat_{{ $valore }}">{{ $etichetta }}</label>
                        </div>
                    @endforeach
                </div>
                <div class="col-md-6">
                    <span class="form-label d-block">Altri metodi di pagamento da escludere</span>
                    @foreach (\App\Settings\AsdFiscoSettings::METODI as $valore => $etichetta)
                        @continue($valore === \App\Settings\AsdFiscoSettings::METODO_CONTANTI)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="fisco_metodo_{{ $valore }}" name="detrazione_metodi_esclusi[]" value="{{ $valore }}" @checked(in_array($valore, (array) $metodiEsclusi, true))>
                            <label class="form-check-label" for="fisco_metodo_{{ $valore }}">{{ $etichetta }}</label>
                        </div>
                    @endforeach
                    <div class="form-text">I pagamenti in contanti sono sempre esclusi dalla nota per la detrazione.</div>
                </div>
            </div>
            <div class="form-text mb-3">
                Chi ha pagato (es. il genitore) si indica alla registrazione del pagamento; per i soci minorenni si propone il tutore della scheda, con il suo codice fiscale.
            </div>

            <h3 class="h6 mt-4">Piede delle ricevute</h3>
            <div class="mb-3">
                <label class="form-label visually-hidden" for="fisco_piede">Piede delle ricevute</label>
                <textarea class="form-control @error('ricevuta_piede') is-invalid @enderror" id="fisco_piede" name="ricevuta_piede" rows="2" maxlength="{{ \App\Settings\AsdFiscoSettings::LUNGHEZZA_MASSIMA_TESTO }}">{{ old('ricevuta_piede', $fisco->ricevuta_piede) }}</textarea>
                @error('ricevuta_piede')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Parte dalla frase stampata finora. Vuoto: nessuna frase. Se stampate la nota per la detrazione, verificate che il piede non la contraddica.</div>
            </div>

            <h3 class="h6 mt-4">Attività commerciali</h3>
            <p class="text-muted small mb-2">
                La natura (istituzionale o commerciale) si sceglie su corsi, piani di abbonamento e categorie di prima nota.
                Le ricevute delle quote commerciali riportano la natura e, con l'IVA attiva, lo scorporo dal prezzo (i prezzi si intendono IVA compresa).
                La fatturazione elettronica resta fuori dal gestionale.
            </p>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="form-check form-switch mt-md-4">
                        <input type="hidden" name="iva_attiva" value="0">
                        <input class="form-check-input @error('iva_attiva') is-invalid @enderror" type="checkbox" role="switch" id="fisco_iva" name="iva_attiva" value="1" @checked(old('iva_attiva', $fisco->iva_attiva)) @disabled(blank($associazione->partita_iva) && ! $fisco->iva_attiva)>
                        <label class="form-check-label" for="fisco_iva">Scorpora l'IVA sulle ricevute e sui movimenti commerciali di prima nota</label>
                        @error('iva_attiva')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @if (blank($associazione->partita_iva))
                        <div class="form-text">Serve la partita IVA nei dati dell'associazione.</div>
                    @endif
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="fisco_aliquota">Aliquota IVA predefinita (%)</label>
                    <input type="number" class="form-control @error('aliquota_iva_default') is-invalid @enderror" id="fisco_aliquota" name="aliquota_iva_default" min="0.01" max="99.99" step="0.01" value="{{ old('aliquota_iva_default', $fisco->aliquota_iva_default) }}">
                    @error('aliquota_iva_default')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label" for="fisco_nota_commerciale">Nota sulle ricevute commerciali</label>
                    <textarea class="form-control @error('nota_commerciale') is-invalid @enderror" id="fisco_nota_commerciale" name="nota_commerciale" rows="2" maxlength="{{ \App\Settings\AsdFiscoSettings::LUNGHEZZA_MASSIMA_TESTO }}">{{ old('nota_commerciale', $fisco->nota_commerciale) }}</textarea>
                    @error('nota_commerciale')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Vuota di proposito: scrivetela con il consulente.</div>
                </div>
            </div>

            <h3 class="h6 mt-4">Natura delle categorie di prima nota</h3>
            @if ($categorieMovimento->isEmpty())
                <p class="text-muted small">Le categorie compaiono al primo accesso alla prima nota.</p>
            @else
                <p class="text-muted small mb-2">
                    Un movimento senza natura propria prende quella della sua categoria; il report economico le separa.
                    Aliquota IVA, codice di esenzione, IVA detraibile e nuove categorie: <a href="{{ route('categorie-movimento.index') }}" data-link-categorie-iva>Categorie e IVA</a>.
                </p>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Categoria</th><th>Tipo</th><th>Natura</th></tr></thead>
                        <tbody>
                            @foreach ($categorieMovimento as $categoriaMovimento)
                                <tr>
                                    <td><label for="fisco_natura_{{ $categoriaMovimento->id }}">{{ $categoriaMovimento->nome }}</label></td>
                                    <td>{{ ucfirst($categoriaMovimento->tipo) }}</td>
                                    <td>
                                        <select class="form-select form-select-sm" id="fisco_natura_{{ $categoriaMovimento->id }}" name="categorie_natura[{{ $categoriaMovimento->id }}]">
                                            @foreach (\App\Settings\AsdFiscoSettings::NATURE as $valore => $etichetta)
                                                <option value="{{ $valore }}" @selected(old('categorie_natura.'.$categoriaMovimento->id, $categoriaMovimento->natura) === $valore)>{{ $etichetta }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <button type="submit" class="btn btn-primary mt-2"><i class="bi bi-save me-1"></i>Salva ricevute e fisco</button>
        </form>
    </div>
</div>
