@php
    $mod = $associazione->moduli();
    $campiPers = \App\Models\CampoPersonalizzato::query()->forAssociazione($associazione->id)->orderBy('ordine')->orderBy('nome_campo')->get(['id', 'nome_campo']);
    $documentiPubblici = \App\Models\Documento::allTenants()->where('associazione_id', $associazione->id)->pubblici()->orderBy('nome_file')->get(['id', 'nome_file']);
    $etichetteCampi = \App\Services\Struttura\RequiredFieldsService::LABELS;
    $righeConsensi = array_merge($mod->elencoConsensi(), array_fill(0, 3, ['chiave' => '', 'testo' => '', 'obbligatorio' => false, 'link_url' => null]));
@endphp
<form method="POST" action="{{ route('configurazioni.moduli') }}">
    @csrf
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-palette me-2"></i>Aspetto</span>
            <a class="small" href="{{ route('preiscrizione.show', ['associazione' => $associazione->id]) }}" target="_blank" rel="noopener">
                Apri il modulo di pre-iscrizione <i class="bi bi-box-arrow-up-right"></i>
            </a>
        </div>
        <div class="card-body">
            <p class="text-muted small">Valgono per il modulo di pre-iscrizione, l'iscrizione online, la pagina della privacy e il mini-sito.</p>
            <div class="row g-3 align-items-end">
                <div class="col-sm-4">
                    <label class="form-label" for="mod_colore">Colore principale</label>
                    <input type="color" class="form-control form-control-color w-100 @error('colore_primario') is-invalid @enderror" id="mod_colore" name="colore_primario" value="{{ old('colore_primario', $mod->colore_primario) }}">
                    @error('colore_primario')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-sm-8">
                    <div class="form-check form-switch">
                        <input type="hidden" name="mostra_logo" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="mod_logo" name="mostra_logo" value="1" @checked(old('mostra_logo', $mod->mostra_logo))>
                        <label class="form-check-label" for="mod_logo">Mostra il logo dell'associazione</label>
                    </div>
                    @unless ($associazione->logoUrl())
                        <div class="form-text"><a href="{{ route('configurazioni.index', ['section' => 'logo']) }}">Carica il logo</a> per mostrarlo nei moduli.</div>
                    @endunless
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-translate me-2"></i>Lingue del sito pubblico</div>
        <div class="card-body">
            @foreach (\App\Services\FrontendPubblico\LinguaSito::LINGUE as $codice => $lingua)
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="checkbox" name="lingue[]" value="{{ $codice }}" id="mod_lingua_{{ $codice }}" @checked(in_array($codice, old('lingue', $mod->lingue ?? []), true))>
                    <label class="form-check-label" for="mod_lingua_{{ $codice }}" lang="{{ $codice }}">{{ $lingua }}</label>
                </div>
            @endforeach
            <div class="form-text">L'italiano c'è sempre. Si traducono pulsanti, moduli e avvisi; eventi, documenti e informativa restano come li scrivi. Le email automatiche partono nella lingua scelta da ciascun socio; quelle che scrivi tu restano come le scrivi.</div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-globe me-2"></i>Sito dell'associazione</div>
        <div class="card-body">
            <label class="form-label" for="mod_sito">Indirizzo del sito</label>
            <input type="url" class="form-control @error('sito_web') is-invalid @enderror" id="mod_sito" name="sito_web" maxlength="255" value="{{ old('sito_web', $mod->sito_web) }}" placeholder="https://www.esempio.it">
            @error('sito_web')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">Chi si iscrive online senza account, compila un modulo online, dona o prenota un evento trova alla fine il pulsante per tornarci. Per riportarlo a una pagina precisa dello stesso sito aggiungi <code class="text-break">?ritorno=https://www.esempio.it/pagina</code> al link del modulo, delle donazioni o degli eventi. Gli altri siti vengono ignorati, anche con o senza «www».</div>
            <hr>
            <label class="form-label" for="mod_accessibilita">Dichiarazione di accessibilità (facoltativa)</label>
            <input type="url" class="form-control @error('dichiarazione_accessibilita') is-invalid @enderror" id="mod_accessibilita" name="dichiarazione_accessibilita" maxlength="255" value="{{ old('dichiarazione_accessibilita', $mod->dichiarazione_accessibilita) }}" placeholder="https://www.esempio.it/accessibilita">
            @error('dichiarazione_accessibilita')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">Se scrivi l'indirizzo, in fondo alle pagine pubbliche compare il link accanto all'informativa sulla privacy.</div>
            <hr>
            <label class="form-label" for="calendario_ics">Calendario degli eventi</label>
            <div class="input-group">
                <input type="text" class="form-control font-monospace" id="calendario_ics" value="{{ route('pubblico.calendario.ics', $associazione->slug) }}" readonly>
                <button type="button" class="btn btn-outline-secondary" data-copia-da="calendario_ics" data-copia-feedback="Copiato" data-copia-ripristina="2000">Copia</button>
            </div>
            <div class="form-text">Da mettere come link nel sito o da aggiungere a Google Calendar, Apple Calendar o Outlook: si aggiorna da solo. Contiene gli eventi pubblicati aperti a tutti, non quelli riservati ai soci.</div>
            <div class="form-check form-switch mt-2">
                <input class="form-check-input" type="checkbox" role="switch" id="mod_calendario_aperto" name="calendario_aperto" value="1" @checked(old('calendario_aperto', $mod->calendario_aperto))>
                <label class="form-check-label" for="mod_calendario_aperto">Lascialo aperto anche con il mini-sito spento</label>
            </div>
            @unless ($associazione->frontend_pubblico_attivo || $mod->calendario_aperto)
                <div class="form-text text-danger">Ora il mini-sito è spento: finché non accendi l'interruttore l'indirizzo non risponde.</div>
            @endunless
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-card-text me-2"></i>Testi della pre-iscrizione</div>
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label" for="mod_titolo">Titolo</label>
                <input type="text" class="form-control" id="mod_titolo" name="titolo_preiscrizione" maxlength="150" value="{{ old('titolo_preiscrizione', $mod->titolo_preiscrizione) }}" placeholder="Richiesta di pre-iscrizione">
            </div>
            <div class="mb-3">
                <label class="form-label" for="mod_intro">Testo introduttivo</label>
                <textarea class="form-control" id="mod_intro" name="intro_preiscrizione_html" rows="4" maxlength="5000" placeholder="Benvenuto! Compila il modulo per chiedere l'iscrizione…">{{ old('intro_preiscrizione_html', $mod->intro_preiscrizione_html) }}</textarea>
                <div class="form-text">Ammessi grassetto, corsivo, elenchi e link; il resto viene rimosso.</div>
            </div>
            <div>
                <label class="form-label" for="mod_conferma">Messaggio dopo l'invio</label>
                <input type="text" class="form-control" id="mod_conferma" name="messaggio_conferma" maxlength="500" value="{{ old('messaggio_conferma', $mod->messaggio_conferma) }}" placeholder="La tua richiesta è stata inviata con successo! Riceverai una comunicazione quando sarà approvata.">
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-ui-checks me-2"></i>Campi della pre-iscrizione</div>
        <div class="card-body">
            <p class="text-muted small mb-2">Nome, cognome ed email sono sempre presenti. Quali campi sono obbligatori si decide in <a href="{{ route('configurazioni.index', ['section' => 'campi-obbligatori']) }}">Campi obbligatori</a>.</p>
            <div class="d-flex flex-wrap gap-3 mb-3">
                @foreach (\App\Settings\ModuliSettings::CAMPI_NASCONDIBILI as $campo)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="campi_visibili[]" value="{{ $campo }}" id="mod_campo_{{ $campo }}" @checked($mod->campoVisibile($campo))>
                        <label class="form-check-label" for="mod_campo_{{ $campo }}">{{ $etichetteCampi[$campo] ?? $campo }}</label>
                    </div>
                @endforeach
            </div>
            @if ($campiPers->isNotEmpty())
                <h3 class="h6 mt-2">Campi personalizzati</h3>
                <div class="d-flex flex-wrap gap-3">
                    @foreach ($campiPers as $campoPers)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="campi_personalizzati[]" value="{{ $campoPers->id }}" id="mod_cp_{{ $campoPers->id }}"
                                   @checked($mod->campi_personalizzati_preiscrizione === null || in_array($campoPers->id, $mod->campi_personalizzati_preiscrizione, true))>
                            <label class="form-check-label" for="mod_cp_{{ $campoPers->id }}">{{ $campoPers->nome_campo }}</label>
                        </div>
                    @endforeach
                </div>
            @endif
            {{-- issue #63: campi scelti per la preiscrizione che sono stati eliminati --}}
            @php
                $campiPreiscrizioneEliminati = isset($associazione) ? app(\App\Support\RiferimentiOrfani::class)->campiPreiscrizione($associazione->id) : [];
            @endphp
            @if ($campiPreiscrizioneEliminati !== [])
                <div class="alert alert-warning py-2 small mt-2 mb-0" data-campi-eliminati>
                    {{ count($campiPreiscrizioneEliminati) === 1 ? 'Un campo personalizzato scelto per la preiscrizione è stato eliminato' : count($campiPreiscrizioneEliminati).' campi personalizzati scelti per la preiscrizione sono stati eliminati' }}
                    e non compare più nel modulo. Salvando questa pagina il riferimento viene tolto.
                </div>
            @endif
            <div class="form-text mt-2">Per aggiungere nuovi campi: <a href="{{ route('configurazioni.index', ['section' => 'campi-obbligatori']) }}">campi personalizzati</a>.</div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-file-earmark-text me-2"></i>Statuto e informativa</div>
        <div class="card-body">
            <p class="text-muted small">Si scelgono tra i documenti pubblicati in <a href="{{ route('documenti.index') }}">Documenti</a> con «Trasparenza». I moduli li collegano; nell'iscrizione online arrivano i link nell'email di conferma e i PDF, fino a {{ intdiv(\App\Services\Moduli\DocumentiModulo::PESO_ALLEGATI, 1024 * 1024) }} MB in tutto, nel riepilogo della richiesta.</p>
            @unless ($associazione->isVisibilePubblicamente())
                <div class="alert alert-warning py-2 small">Il mini-sito è spento: finché resta così i documenti non si aprono e i moduli non li mostrano.</div>
            @endunless
            <div class="row g-3">
                @foreach (['documento_statuto' => 'Statuto', 'documento_informativa' => 'Informativa sulla privacy'] as $campo => $etichetta)
                    @php $sceltoDoc = old($campo, $mod->{$campo}); @endphp
                    <div class="col-md-6">
                        <label class="form-label" for="mod_{{ $campo }}">{{ $etichetta }}</label>
                        <select class="form-select @error($campo) is-invalid @enderror" id="mod_{{ $campo }}" name="{{ $campo }}">
                            <option value="">{{ $campo === 'documento_statuto' ? 'Nessuno' : 'Pagina dell\'informativa' }}</option>
                            @foreach ($documentiPubblici as $documentoPubblico)
                                <option value="{{ $documentoPubblico->id }}" @selected($sceltoDoc === $documentoPubblico->id)>{{ $documentoPubblico->nome_file }}</option>
                            @endforeach
                        </select>
                        @error($campo)<div class="invalid-feedback">{{ $message }}</div>@enderror
                        @if ($mod->{$campo} !== null && ! $documentiPubblici->contains('id', $mod->{$campo}))
                            <div class="form-text text-danger">Il documento scelto non è più pubblico: i moduli non lo mostrano. Scegline un altro.</div>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="form-check form-switch mt-3">
                <input class="form-check-input" type="checkbox" role="switch" id="mod_accetta_statuto" name="accetta_statuto" value="1" @checked(old('accetta_statuto', $mod->accetta_statuto))>
                <label class="form-check-label" for="mod_accetta_statuto">Chiedi di accettare lo Statuto</label>
            </div>
            <div class="form-text">Aggiunge una casella obbligatoria. Con la risposta restano registrati il nome del documento e l'impronta del file. L'informativa si dichiara letta, non accettata.</div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-check2-square me-2"></i>Consensi aggiuntivi</div>
        <div class="card-body">
            <p class="text-muted small">Caselle mostrate sotto il consenso privacy nella pre-iscrizione e nell'iscrizione online (es. newsletter, uso delle foto). Ogni risposta viene registrata con il testo esatto, la data e l'indirizzo IP. Per toglierne una, svuota il testo.</p>
            @error('consensi')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror
            @foreach ($righeConsensi as $i => $consenso)
                <div class="row g-2 align-items-center mb-2">
                    <input type="hidden" name="consensi[{{ $i }}][chiave]" value="{{ $consenso['chiave'] }}">
                    <div class="col-md-6">
                        <label class="visually-hidden" for="mod_cons_{{ $i }}">Testo del consenso {{ $i + 1 }}</label>
                        <input type="text" class="form-control form-control-sm" id="mod_cons_{{ $i }}" name="consensi[{{ $i }}][testo]" maxlength="500" value="{{ old('consensi.'.$i.'.testo', $consenso['testo']) }}" placeholder="Es. Acconsento a ricevere la newsletter dell'associazione">
                    </div>
                    <div class="col-md-4">
                        <label class="visually-hidden" for="mod_link_{{ $i }}">Link di approfondimento</label>
                        <input type="url" class="form-control form-control-sm" id="mod_link_{{ $i }}" name="consensi[{{ $i }}][link_url]" value="{{ old('consensi.'.$i.'.link_url', $consenso['link_url']) }}" placeholder="Link facoltativo (https://…)">
                    </div>
                    <div class="col-md-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="consensi[{{ $i }}][obbligatorio]" value="1" id="mod_obbl_{{ $i }}" @checked(old('consensi.'.$i.'.obbligatorio', $consenso['obbligatorio']))>
                            <label class="form-check-label small" for="mod_obbl_{{ $i }}">Obbligatorio</label>
                        </div>
                    </div>
                </div>
            @endforeach
            <div class="form-text">Salvando compaiono altre righe vuote per nuovi consensi.</div>
        </div>
    </div>

    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva moduli pubblici</button>
</form>
