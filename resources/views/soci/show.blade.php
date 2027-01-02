@extends('layouts.app')

@section('title', $socio->nome_completo.' - '.session('app_name', config('app.name')))

@section('content')
    @php
        // Errori delle finestre delle quote: il loro tab vince anche su ?tab=
        $erroreQuote = in_array(old('_form'), ['quota', 'pagamento_quota', 'incassa_insieme'], true) && $errors->any();
        // Errori del caricamento documenti: si riapre il tab Documenti
        $tab = $erroreQuote ? 'quote-tessere' : request('tab', match (true) {
            // Errori del form del tesseramento sportivo: si riapre il tab Sport
            in_array(old('_form'), ['tesseramento_sportivo', 'iscrizione_corso', 'carnet'], true) && $errors->any() => 'sport',
            $errors->hasAny(['file', 'tipo_documento', 'sottotipo', 'data_rilascio', 'data_scadenza']) => 'documenti',
            default => 'anagrafica',
        });
        $badgeStato = match ($socio->stato) {
            'Attivo' => 'success',
            'In Attesa' => 'warning',
            'In Attesa di Pagamento' => 'info',
            'Sospeso', 'Non ammesso' => 'secondary',
            default => 'danger',
        };
        // f.23: badge documenti scaduti / in scadenza nella scheda socio
        $documentiScaduti = $socio->documenti->filter->isScaduto();
        $documentiInScadenza = $socio->documenti->filter->isInScadenza();
    @endphp

    @php
        $haFoto = $socio->getFirstMedia(\App\Models\Socio::COLLEZIONE_FOTO) !== null;
        $tesseraCorrente = $socio->ultimaTessera;
        $associazioneSocio = $socio->associazione;
        $inizialiSocio = mb_strtoupper(mb_substr((string) $socio->nome, 0, 1).mb_substr((string) $socio->cognome, 0, 1));
        $versatoTotale = $vedeQuote ? $riepilogoQuote['versato'] : null;
        $anniSocio = $socio->data_iscrizione ? (int) $socio->data_iscrizione->diffInYears(\App\Support\OraItaliana::oggi()) : null;
        $numeroTessere = $socio->tessere()->count();
    @endphp

    <div class="profile-hero">
        <div class="profile-cover"></div>
        <div class="profile-main">
            @if ($haFoto)
                <img src="{{ route('soci.foto.show', $socio) }}" alt="Foto di {{ $socio->nome }} {{ $socio->cognome }}" class="avatar avatar-xl" style="object-fit: cover">
            @else
                <span class="avatar avatar-xl tone-{{ abs(crc32((string) $socio->id)) % 6 }}" aria-hidden="true">{{ $inizialiSocio }}</span>
            @endif
            <div class="profile-id">
                <h1>
                    {{ $socio->nome_completo }}
                    <span class="badge bg-{{ $badgeStato }}">{{ $socio->stato }}</span>
                    @if ($associazioneSocio?->asd()->attiva && $socio->qualifica !== \App\Models\Socio::QUALIFICA_SOCIO && isset(\App\Models\Socio::QUALIFICHE[$socio->qualifica]))
                        <span class="badge bg-light text-dark border" title="Qualifica (modalità ASD/SSD)" data-qualifica="{{ $socio->qualifica }}"><i class="bi bi-trophy"></i>{{ \App\Models\Socio::QUALIFICHE[$socio->qualifica] }}</span>
                    @endif
                    @if ($socio->isMinorenne())
                        <span class="badge bg-info" title="Socio minorenne (f.22)"><i class="bi bi-person-exclamation"></i>Minorenne</span>
                    @endif
                    {{-- Certificato medico (modalità ASD/SSD, issue #83): dato sanitario, solo con accesso ai documenti --}}
                    @if ($associazioneSocio?->asd()->attiva && auth()->user()?->can('viewAny', \App\Models\DocumentoSocio::class))
                        @php
                            $certificatiMedici = app(\App\Services\Asd\CertificatiMedici::class);
                            $certificatoCorrente = $certificatiMedici->documentoCorrente($socio);
                            $statoCertificato = $certificatiMedici->valuta($socio, $certificatoCorrente, $associazioneSocio->asd());
                        @endphp
                        <span class="badge {{ \App\Services\Asd\CertificatiMedici::BADGE[$statoCertificato] }}" title="{{ $certificatiMedici->descrizione($statoCertificato, $certificatoCorrente) }}" data-stato-certificato="{{ $statoCertificato }}">
                            <i class="bi bi-heart-pulse"></i>Certificato {{ \Illuminate\Support\Str::lower(\App\Services\Asd\CertificatiMedici::ETICHETTE[$statoCertificato]) }}
                        </span>
                    @endif
                    @if ($documentiScaduti->isNotEmpty())
                        <span class="badge bg-danger" title="Documenti scaduti"><i class="bi bi-exclamation-triangle"></i>{{ $documentiScaduti->count() }} {{ $documentiScaduti->count() === 1 ? 'documento scaduto' : 'documenti scaduti' }}</span>
                    @endif
                    @if ($documentiInScadenza->isNotEmpty())
                        <span class="badge bg-warning" title="Documenti in scadenza"><i class="bi bi-hourglass-split"></i>{{ $documentiInScadenza->count() }} in scadenza</span>
                    @endif
                    {{-- Contatore "porta un amico" (f.23 piano "Organizzazione 3" — modulo relazioni) --}}
                    @includeIf('relazioni.soci._referral-badge', ['socio' => $socio])
                </h1>
                <div class="profile-facts">
                    <span><i class="bi bi-person-vcard"></i>Socio n. {{ $socio->numero_socio }}</span>
                    @if ($socio->citta)
                        <span><i class="bi bi-geo-alt"></i>{{ $socio->citta }}{{ $socio->provincia ? ' ('.$socio->provincia.')' : '' }}</span>
                    @endif
                    @if ($socio->data_iscrizione)
                        <span><i class="bi bi-calendar3"></i>Socio dal {{ $socio->data_iscrizione->locale('it')->translatedFormat('F Y') }}</span>
                    @endif
                    @if ($socio->sede)
                        <span><i class="bi bi-building"></i>{{ $socio->sede->nome }}</span>
                    @endif
                </div>
                @if ($socio->tags->isNotEmpty())
                    <div class="d-flex flex-wrap gap-1 mt-2">
                        @foreach ($socio->tags as $tag)
                            <span class="badge tag-chip" style="--tag: {{ $tag->colore ?: '#8A90A0' }}">{{ $tag->nome_tag }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
            <div class="profile-actions">
                {{-- Contatti rapidi (f.10) + email diretta (f.12) — modulo comunicazione --}}
                @includeIf('comunicazione.soci._contatti-rapidi', ['socio' => $socio, 'dimensione' => 'md'])
                @includeIf('comunicazione.soci._invia-email', ['socio' => $socio])
                @if ($socio->isMinorenne() && app(\App\Services\Asd\SchedeMinori::class)->raggiungibile($socio))
                    @can('leggiSchedaMinore', $socio)
                        <a href="{{ route('soci.scheda-minore', $socio) }}" class="btn btn-outline-secondary"><i class="bi bi-shield-lock"></i>Scheda del minore</a>
                    @endcan
                @endif
                @can('esportaDatiPersonali', $socio)
                    <a href="{{ route('soci.dati-personali', $socio) }}" class="btn btn-outline-secondary" title="Archivio ZIP con tutti i dati personali del socio (richiesta di accesso GDPR)"><i class="bi bi-file-earmark-zip"></i>Dati personali</a>
                @endcan
                @foreach ($azioniEsterne as $azione)
                    <form method="POST" action="{{ route('azioni-esterne.avvia', $azione) }}">
                        @csrf
                        <input type="hidden" name="da" value="scheda">
                        <input type="hidden" name="soci_ids[]" value="{{ $socio->id }}">
                        <button type="submit" class="btn btn-outline-secondary" data-conferma="Avviare «{{ $azione->nome }}» per questo socio? La richiesta va a {{ parse_url($azione->url, PHP_URL_HOST) }}."><i class="bi {{ $azione->icona }}"></i>{{ $azione->nome }}</button>
                    </form>
                @endforeach
                @foreach (app(\App\Plugin\Agganci::class)->visibili(\App\Plugin\Agganci::SCHEDA_SOCIO, ['socio' => $socio->id]) as $voce)
                    <a href="{{ $voce['url'] }}" class="btn btn-outline-secondary"><i class="bi {{ $voce['icona'] }}"></i>{{ $voce['titolo'] }}</a>
                @endforeach
                @can('update', $socio)
                @if ($socio->oidc_sub !== null)
                    <form method="POST" action="{{ route('soci.oidc.scollega', $socio) }}" data-conferma="Scollegare l'account {{ app(\App\Services\Accesso\OidcSoci::class)->nome() }} con cui il socio entra nell'area soci? Potrà ricollegarlo dal suo profilo.">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-outline-secondary" title="Il socio entra nell'area soci con {{ app(\App\Services\Accesso\OidcSoci::class)->nome() }}"><i class="bi bi-shield-x"></i>Scollega {{ app(\App\Services\Accesso\OidcSoci::class)->nome() }}</button>
                    </form>
                @endif
                <a href="{{ route('soci.edit', $socio) }}" class="btn btn-primary"><i class="bi bi-pencil"></i>Modifica</a>
                @endcan
            </div>
        </div>
    @php
        $tabs = ['anagrafica' => 'Anagrafica', 'quote-tessere' => $vedeQuote ? 'Quote e Tessere' : 'Tessere', 'tesseramento' => 'Tesseramento', 'vita-sociale' => 'Vita sociale', 'documenti' => 'Documenti'];
        // Tab Sport (modalità ASD/SSD, issue #83): tesseramenti sportivi
        // (permessi delle tessere) e corsi e carnet (modulo corsi)
        $sportTesseramenti = $associazioneSocio?->asd()->attiva && auth()->user()?->can('viewAny', \App\Models\TesseramentoSportivo::class);
        $sportCorsi = $associazioneSocio?->corsi() !== null && auth()->user()?->can('viewAny', \App\Models\Corso::class);
        if ($sportTesseramenti || $sportCorsi) {
            $tabs['sport'] = $associazioneSocio->asd()->attiva ? 'Sport' : 'Corsi';
        }
        // Tab Note interne (f.3 piano "Gestione 2" — modulo operativita)
        if (\Illuminate\Support\Facades\Route::has('soci.note.store')) {
            $tabs['note'] = 'Note';
        }
        // Tab Volontariato (f.1/f.2/f.5 piano "Organizzazione 3" — modulo volontari-turni)
        if (\Illuminate\Support\Facades\Route::has('volontari.profilo.update')) {
            $tabs['volontariato'] = 'Volontariato';
        }
        // Tab Prestiti attrezzature (f.10 piano "Organizzazione 3" — modulo spazi-risorse)
        if (\Illuminate\Support\Facades\Route::has('prestiti.index')) {
            $tabs['prestiti'] = 'Prestiti';
        }
        // Tab Estratto conto (issue #61)
        if (\Illuminate\Support\Facades\Route::has('soci.estratto-conto.export') && auth()->user()?->can('viewAny', \App\Models\Quota::class)) {
            $tabs['estratto-conto'] = 'Estratto conto';
        }
        $tabs['storico'] = 'Storico';
    @endphp
        <ul class="nav nav-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <li class="nav-item" role="presentation">
                    <button class="nav-link {{ $tab === $key ? 'active' : '' }}" data-bs-toggle="tab"
                            data-bs-target="#tab-{{ $key }}" type="button" role="tab">{{ $label }}</button>
                </li>
            @endforeach
        </ul>
    </div>

    <div class="tab-content mb-4">
        {{-- Tab Anagrafica --}}
        <div class="tab-pane fade {{ $tab === 'anagrafica' ? 'show active' : '' }}" id="tab-anagrafica" role="tabpanel">
            <div class="row g-4">
                <div class="col-lg-5 d-flex flex-column gap-4">
                    {{-- Tessera digitale --}}
                    @if ($tesseraCorrente)
                        @php
                            $tesseraValida = $tesseraCorrente->stato === 'Attiva' && ($tesseraCorrente->data_scadenza === null || $tesseraCorrente->data_scadenza->gte(\App\Support\OraItaliana::oggi()));
                        @endphp
                        <div class="member-card">
                            <div class="mc-assoc">
                                <span class="avatar avatar-sm avatar-square">{{ mb_strtoupper(mb_substr((string) $associazioneSocio?->nome, 0, 2)) }}</span>
                                <div>
                                    <b>{{ $associazioneSocio?->nome }}</b>
                                    <small>Tessera socio {{ $tesseraCorrente->annoScritto() }}</small>
                                </div>
                                <span class="mc-state">{{ $tesseraValida ? 'Valida' : $tesseraCorrente->stato }}</span>
                            </div>
                            <div class="mc-name">{{ $socio->nome_completo }}</div>
                            <div class="mc-num">{{ $tesseraCorrente->numero_tessera }}</div>
                            <div class="mc-meta">
                                {{ $socio->categoriaSocio?->nome ?? $socio->tipoSocio?->nome ?? 'Socio' }}
                                @if ($tesseraCorrente->data_scadenza)
                                    · scade {{ $tesseraCorrente->data_scadenza->format('d/m/Y') }}
                                @endif
                            </div>
                            @php
                                $qrTessera = rescue(fn () => app(\App\Services\Tessere\TesseraQrService::class)->generateDataUri(app(\App\Services\Tessere\TesseraQrService::class)->verificationUrl($tesseraCorrente)), null, false);
                            @endphp
                            @if ($qrTessera)
                                <span class="mc-qr"><img src="{{ $qrTessera }}" alt="QR di verifica della tessera {{ $tesseraCorrente->numero_tessera }}"></span>
                            @endif
                        </div>
                        @if ($tesseraCorrente->motivoNonInviabile() === null)
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                @include('tessere.partials.bottone-invia', ['tessera' => $tesseraCorrente, 'esteso' => true])
                                @include('tessere.partials.stato-invio', ['tessera' => $tesseraCorrente])
                            </div>
                        @endif
                    @else
                        <div class="member-card is-empty">
                            <div class="fw-semibold text-body">Nessuna tessera</div>
                            <div class="small mt-1">Il socio non ha ancora una tessera emessa.</div>
                            @if (\Illuminate\Support\Facades\Route::has('tessere.index'))
                                <a href="{{ route('tessere.index') }}" class="btn btn-sm btn-soft mt-3">Vai alle tessere</a>
                            @endif
                        </div>
                    @endif

                    <div class="row g-3">
                        <div class="col-6"><div class="mini-stat"><div class="l">Anni da socio</div><div class="v">{{ $anniSocio ?? '—' }}</div></div></div>
                        @if ($versatoTotale !== null)
                        <div class="col-6"><div class="mini-stat"><div class="l">Versato totale</div><div class="v">€ {{ number_format($versatoTotale, $versatoTotale >= 1000 ? 0 : 2, ',', '.') }}</div></div></div>
                        @endif
                        <div class="col-6"><div class="mini-stat"><div class="l">Tessere emesse</div><div class="v">{{ $numeroTessere }}</div></div></div>
                        <div class="col-6"><div class="mini-stat"><div class="l">Documenti</div><div class="v">{{ $socio->documenti->count() }}</div></div></div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            <div class="section-label">Foto</div>
                            <div class="d-flex flex-wrap align-items-start gap-3">
                @can('update', $socio)
                                <form method="POST" action="{{ route('soci.foto.store', $socio) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-start" id="formFotoSocio">
                                    @csrf
                                    <div>
                                        <label for="foto" class="form-label small mb-1">{{ $haFoto ? 'Sostituisci foto' : 'Foto per la tessera' }}</label>
                                        <input type="file" name="foto" id="foto" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm @error('foto') is-invalid @enderror" required>
                                        @error('foto')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                        {{-- Scatto dal telefono: il file passa nel campo "foto" (main.js) e ne riceve l'anteprima --}}
                                        @include('partials.scatta-foto', ['per' => 'foto'])
                                        <div class="form-text">Viene ritagliata in 4:5 (480 × 600 px) e raddrizzata; posizione GPS e altri metadati vengono tolti.</div>
                                    </div>
                                    <div class="d-none text-center" id="fotoAnteprimaBox">
                                        <canvas id="fotoAnteprima" width="96" height="120" class="border rounded" aria-label="Anteprima del ritaglio 4:5"></canvas>
                                        <div class="small text-muted">Anteprima</div>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-outline-primary mt-4"><i class="bi bi-upload me-1"></i>Carica</button>
                                </form>
                                @if ($haFoto)
                                    <form method="POST" action="{{ route('soci.foto.destroy', $socio) }}" class="mt-4" data-conferma="Rimuovere la foto?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Rimuovi</button>
                                    </form>
                                @endif
                            @endcan
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7 d-flex flex-column gap-4">
                    <div class="card">
                        <div class="card-body">
                            <div class="section-label">Dati personali</div>
                            <dl class="kv">
                                @if ($socio->dati_ridotti_il !== null) <dt>Dati</dt><dd>Ridotti il {{ \App\Support\OraItaliana::di($socio->dati_ridotti_il)?->format('d/m/Y') }} per fine del periodo di conservazione</dd> @endif
                                <dt>Email</dt><dd>{{ $socio->email ?: 'N/D' }} @if ($socio->emailNonFunziona())<span class="badge bg-danger">Non funziona</span> <span class="small text-muted">{{ $socio->email_errore }}</span>@endif</dd>
                                <dt>Telefono</dt><dd>{{ $socio->telefono ?: 'N/D' }}</dd>
                                <dt>Codice Fiscale</dt><dd>{{ $socio->codice_fiscale ?: 'N/D' }}</dd>
                                <dt>Data di Nascita</dt><dd>{{ $socio->data_nascita?->format('d/m/Y') ?? 'N/D' }}</dd>
                                <dt>Sesso</dt><dd>{{ match ($socio->sesso) { 'F' => 'Femmina', 'M' => 'Maschio', default => 'N/D' } }}</dd>
                                <dt>Luogo di Nascita</dt>
                                <dd>{{ $socio->luogo_nascita ?: 'N/D' }}@if ($socio->provincia_nascita && $socio->provincia_nascita !== 'EE') ({{ $socio->provincia_nascita }})@elseif ($socio->provincia_nascita === 'EE') <span class="text-muted">· estero</span>@endif</dd>
                                @if ($socio->isMinorenne() || $socio->hasTutore())
                                    <dt>Tutore</dt>
                                    <dd>
                                        {{ $socio->tutore_nome ?: 'N/D' }}
                                        @if ($socio->tutore_telefono)<span class="text-muted">· <i class="bi bi-telephone me-1"></i>{{ $socio->tutore_telefono }}</span>@endif
                                        @if ($socio->tutore_email)<span class="text-muted">· <i class="bi bi-envelope me-1"></i>{{ $socio->tutore_email }}</span>@endif
                                        @if ($socio->tutore_codice_fiscale)<span class="text-muted" data-tutore-cf>· C.F. {{ $socio->tutore_codice_fiscale }}</span>@endif
                                    </dd>
                                @endif
                                <dt>Data Iscrizione</dt><dd>{{ $socio->data_iscrizione?->format('d/m/Y') ?? 'N/D' }}</dd>
                                <dt>Indirizzo</dt>
                                <dd>{{ trim(($socio->indirizzo ?? '').' '.($socio->cap ?? '').' '.($socio->citta ?? '').' '.($socio->provincia ?? '')) ?: 'N/D' }}</dd>
                                <dt>Tipo Socio</dt><dd>{{ $socio->tipoSocio?->nome ?? 'N/D' }}</dd>
                                <dt>Categoria</dt><dd>{{ $socio->categoriaSocio?->nome ?? 'N/D' }}</dd>
                                <dt>Sede</dt><dd>{{ $socio->sede?->nome ?? 'N/D' }}</dd>
                                <dt>Consenso Privacy</dt><dd>{{ $socio->privacy_consenso ? 'Sì' : 'No' }}</dd>
                                @if ($socio->note)
                                    <dt>Note</dt><dd>{{ $socio->note }}</dd>
                                @endif
                                @foreach ($socio->valoriCampiPersonalizzati as $valore)
                                    @if ($valore->campo && filled($valore->valore))
                                        <dt>{{ $valore->campo->nome_campo }}</dt>
                                        <dd>{{ $valore->campo->tipo_campo === 'checkbox' ? ($valore->valore === '1' ? 'Sì' : 'No') : $valore->valore }}</dd>
                                    @endif
                                @endforeach
                            </dl>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            @php
                                $consensiSocio = $socio->consensi()->latest()->get()->unique('chiave');
                            @endphp
                            @if ($consensiSocio->isNotEmpty())
                                <div class="section-label">Consensi</div>
                                <ul class="consent-list">
                                    @foreach ($consensiSocio as $consenso)
                                        <li>
                                            <div>
                                                <div class="text-body">{{ $consenso->testo }}</div>
                                                <div class="who-sub">{{ \App\Support\OraItaliana::di($consenso->created_at)?->format('d/m/Y H:i') }} · {{ str_replace('_', ' ', $consenso->origine) }}</div>
                                                @if ($consenso->documento_nome)<div class="who-sub text-break" @if ($consenso->documento_impronta) title="SHA-256 {{ $consenso->documento_impronta }}" @endif>Documento: {{ $consenso->documento_nome }}@if ($consenso->documento_impronta) · impronta {{ substr($consenso->documento_impronta, 0, 12) }}@endif</div>@endif
                                            </div>
                                            <span class="badge {{ $consenso->accettato ? 'bg-success' : 'bg-secondary' }}">
                                                <span class="visually-hidden">{{ $consenso->accettato ? 'Dato' : 'Non dato' }}:</span>{{ $consenso->accettato ? 'Dato' : 'Negato' }}
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if ($consensiSocio->isEmpty())
                                <div class="section-label">Consensi</div>
                                <p class="text-muted small mb-0">Nessun consenso registrato dai moduli online.</p>
                            @endif
                        </div>
                    </div>

                    {{-- Nucleo familiare (f.20 piano "Gestione 2" — modulo membri) --}}
                    @if (\Illuminate\Support\Facades\Route::has('nuclei.store'))
                        @include('membri.partials.nucleo-socio', ['socio' => $socio])
                    @endif
                </div>
            </div>
        </div>

        {{-- Tab Quote e Tessere --}}
        <div class="tab-pane fade {{ $tab === 'quote-tessere' ? 'show active' : '' }}" id="tab-quote-tessere" role="tabpanel">
            @if ($vedeQuote)
                @include('soci.partials.quote')
            @endif

            <h5 class="{{ $vedeQuote ? 'mt-4' : '' }}">Tessere</h5>
            @if ($socio->tessere->isEmpty())
                <p class="text-muted">Nessuna tessera emessa.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Numero</th><th>Anno</th><th>Scadenza</th><th>Stato</th>@if ($vedeQuote)<th>Costo</th>@endif<th>Verifica QR</th><th class="text-end">Email</th></tr></thead>
                        <tbody>
                            @foreach ($socio->tessere as $tessera)
                                <tr>
                                    <td>{{ $tessera->numero_tessera }}</td>
                                    <td>{{ $tessera->annoScritto() }}</td>
                                    <td>{{ $tessera->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                                    <td><span class="badge bg-{{ $tessera->stato === 'Attiva' ? 'success' : 'secondary' }}">{{ $tessera->stato }}</span></td>
                                    @if ($vedeQuote)
                                        <td>{{ $costoTessera !== null ? '€ '.number_format((float) $costoTessera, 2, ',', '.') : '—' }}</td>
                                    @endif
                                    <td>
                                        @if ($tessera->qr_code_url)
                                            <a href="{{ $tessera->qr_code_url }}" target="_blank" rel="noopener" class="small">
                                                <i class="bi bi-qr-code me-1"></i>Link verifica
                                            </a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @include('tessere.partials.bottone-invia')
                                        @include('tessere.partials.stato-invio')
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- Tab Documenti --}}
        <div class="tab-pane fade {{ $tab === 'documenti' ? 'show active' : '' }}" id="tab-documenti" role="tabpanel">
            @php
                $tipoDocVecchio = old('tipo_documento');
                // Valori inviati da questo form: non quelli del form del tesseramento
                // sportivo (stessi nomi di campo) né array da una richiesta manomessa
                $vecchioDocumento = fn (string $campo): string => ! in_array(old('_form'), ['tesseramento_sportivo', 'iscrizione_corso', 'carnet', 'quota', 'pagamento_quota'], true) && is_string(old($campo)) ? old($campo) : '';
            @endphp
            @can('update', $socio)
            <form method="POST" action="{{ route('soci.documenti.store', $socio) }}" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
                @csrf
                <div class="col-md-4">
                    <label class="form-label" for="doc_file">File *</label>
                    <input type="file" class="form-control @error('file') is-invalid @enderror" id="doc_file" name="file" required>
                    @include('partials.scatta-foto', ['per' => 'doc_file'])
                    @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="doc_descrizione">Descrizione</label>
                    <input type="text" class="form-control" id="doc_descrizione" name="descrizione" maxlength="1000" value="{{ $vecchioDocumento('descrizione') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="doc_tipo">Tipo</label>
                    <select class="form-select" id="doc_tipo" name="tipo_documento"
                            data-mostra-se-valore="{{ \App\Models\DocumentoSocio::TIPO_CERTIFICATO_MEDICO }}" data-mostra-target="doc_certificato">
                        <option value="">—</option>
                        @foreach (\App\Models\DocumentoSocio::TIPI_DOCUMENTO as $tipoKey => $tipoLabel)
                            <option value="{{ $tipoKey }}" @selected($tipoDocVecchio === $tipoKey)>{{ $tipoLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="doc_scadenza">Scadenza</label>
                    <input type="date" class="form-control @error('data_scadenza') is-invalid @enderror" id="doc_scadenza" name="data_scadenza" value="{{ $vecchioDocumento('data_scadenza') }}">
                    @error('data_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                {{-- Certificato medico (modalità ASD/SSD, issue #83): visibile solo con il tipo "Certificato medico" --}}
                <div class="col-md-7" id="doc_certificato" @style(['display: none' => $tipoDocVecchio !== \App\Models\DocumentoSocio::TIPO_CERTIFICATO_MEDICO])>
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label" for="doc_sottotipo">Tipo di certificato</label>
                            <select class="form-select @error('sottotipo') is-invalid @enderror" id="doc_sottotipo" name="sottotipo">
                                <option value="">—</option>
                                @foreach (\App\Models\DocumentoSocio::SOTTOTIPI_CERTIFICATO as $sottotipoKey => $sottotipoLabel)
                                    <option value="{{ $sottotipoKey }}" @selected(old('sottotipo') === $sottotipoKey)>{{ $sottotipoLabel }}</option>
                                @endforeach
                            </select>
                            @error('sottotipo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="doc_rilascio">Data di rilascio</label>
                            <input type="date" class="form-control @error('data_rilascio') is-invalid @enderror" id="doc_rilascio" name="data_rilascio" value="{{ $vecchioDocumento('data_rilascio') }}">
                            @error('data_rilascio')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-upload me-1"></i>Carica</button>
                </div>
            </form>
            @endcan

            @if ($socio->documenti->isEmpty())
                <p class="text-muted">Nessun documento caricato.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>File</th><th>Descrizione</th><th>Tipo</th><th>Scadenza</th><th>Caricato il</th><th class="text-end">Azioni</th></tr></thead>
                        <tbody>
                            @foreach ($socio->documenti as $documento)
                                <tr>
                                    <td>{{ $documento->nome_file }}</td>
                                    <td>{{ $documento->descrizione ?: '—' }}</td>
                                    <td>
                                        {{ $documento->tipo_documento ? (\App\Models\DocumentoSocio::TIPI_DOCUMENTO[$documento->tipo_documento] ?? $documento->tipo_documento) : '—' }}
                                        {{-- Sottotipo e rilascio del certificato: dati sanitari, come il download --}}
                                        @if ($documento->sottotipo && auth()->user()->can('view', $documento))
                                            <div class="small text-muted" data-dettagli-certificato>{{ $documento->etichettaSottotipo() }}@if ($documento->data_rilascio) · rilasciato il {{ $documento->data_rilascio->format('d/m/Y') }}@endif</div>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $documento->data_scadenza?->format('d/m/Y') ?? '—' }}
                                        @if ($documento->isScaduto())
                                            <span class="badge bg-danger">Scaduto</span>
                                        @elseif ($documento->isInScadenza())
                                            <span class="badge bg-warning text-dark">In scadenza</span>
                                        @endif
                                    </td>
                                    <td>{{ \App\Support\OraItaliana::di($documento->created_at)?->format('d/m/Y H:i') }}</td>
                                    <td class="text-end text-nowrap">
                                        {{-- Certificato medico: dato sanitario, si scarica solo con accesso ai documenti --}}
                                        @if (! $documento->isCertificatoMedico() || auth()->user()?->can('view', $documento))
                                        <a href="{{ route('soci.documenti.download', [$socio, $documento]) }}" class="btn btn-sm btn-outline-primary" title="Scarica">
                                            <i class="bi bi-download"></i>
                                        </a>
                                        @endif
                                        {{-- Ogni certificato da verificare, anche non corrente: un rinnovo
                                             anticipato resta dietro al verificato precedente nell'elenco
                                             dei certificati, e da qui si verifica prima della scadenza --}}
                                        @if ($associazioneSocio?->asd()->attiva && $documento->isCertificatoMedico() && ! $documento->isVerificato() && ! $documento->isScaduto())
                                            @can('create', \App\Models\DocumentoSocio::class)
                                                <form method="POST" action="{{ route('certificati-medici.verifica', $documento) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-success" title="Segna come verificato" data-verifica-documento><i class="bi bi-check2"></i></button>
                                                </form>
                                            @endcan
                                        @endif
                                        @if (auth()->user()?->can('update', $socio) && auth()->user()->can('delete', $documento))
                                        <form method="POST" action="{{ route('soci.documenti.destroy', [$socio, $documento]) }}" class="d-inline"
                                              data-conferma="Eliminare definitivamente questo documento?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i></button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- Tab Tesseramento (f.6 piano Vita sociale — modulo rinnovi) --}}
        <div class="tab-pane fade {{ $tab === 'tesseramento' ? 'show active' : '' }}" id="tab-tesseramento" role="tabpanel">
            @include('rinnovi.partials.tab-tesseramento', ['socio' => $socio, 'vedeQuote' => $vedeQuote])
        </div>

        {{-- Tab Vita sociale (f.12 piano Vita sociale — modulo eventi-vita) --}}
        <div class="tab-pane fade {{ $tab === 'vita-sociale' ? 'show active' : '' }}" id="tab-vita-sociale" role="tabpanel">
            @include('eventi-vita._vita-sociale-socio', ['socio' => $socio])
            @if ($attestati->isNotEmpty())
                <h6 class="mt-4 mb-2"><i class="bi bi-award me-1"></i>Attestati di partecipazione</h6>
                <p class="mb-2">Ore dagli attestati nel {{ \App\Support\OraItaliana::oggi()->year }}: <strong>{{ rtrim(rtrim(number_format((float) $attestati->filter(fn ($a) => $a->data_al->year === \App\Support\OraItaliana::oggi()->year)->sum('ore'), 2, ',', '.'), '0'), ',') }}</strong></p>
                <ul class="list-group">
                    @foreach ($attestati as $attestato)
                        <li class="list-group-item">{{ $attestato->titolo }}<div class="text-muted small">{{ $attestato->periodo() }}@if ($attestato->ore !== null), {{ rtrim(rtrim(number_format((float) $attestato->ore, 2, ',', '.'), '0'), ',') }} ore @endif</div></li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- Tab Sport (modalità ASD/SSD, issue #83) --}}
        @if (isset($tabs['sport']))
            <div class="tab-pane fade {{ $tab === 'sport' ? 'show active' : '' }}" id="tab-sport" role="tabpanel">
                @if ($sportTesseramenti)
                    @include('asd.tesseramenti._tab-socio', ['socio' => $socio, 'associazione' => $associazioneSocio])
                @endif
                @if ($sportCorsi)
                    @include('asd.corsi._tab-socio', ['socio' => $socio, 'associazione' => $associazioneSocio, 'separato' => $sportTesseramenti])
                @endif
            </div>
        @endif

        {{-- Tab Note interne (f.3 piano "Gestione 2" — modulo operativita) --}}
        @if (\Illuminate\Support\Facades\Route::has('soci.note.store'))
            <div class="tab-pane fade {{ $tab === 'note' ? 'show active' : '' }}" id="tab-note" role="tabpanel">
                @includeIf('operativita._tab-note', ['socio' => $socio])
            </div>
        @endif

        {{-- Tab Prestiti attrezzature (f.10 piano "Organizzazione 3" — modulo spazi-risorse) --}}
        @if (\Illuminate\Support\Facades\Route::has('prestiti.index'))
            <div class="tab-pane fade {{ $tab === 'prestiti' ? 'show active' : '' }}" id="tab-prestiti" role="tabpanel">
                @includeIf('spazi-risorse.partials.prestiti-socio', ['socio' => $socio])
            </div>
        @endif

        {{-- Tab Volontariato (f.1/f.2/f.5 piano "Organizzazione 3" — modulo volontari-turni) --}}
        @if (\Illuminate\Support\Facades\Route::has('volontari.profilo.update'))
            <div class="tab-pane fade {{ $tab === 'volontariato' ? 'show active' : '' }}" id="tab-volontariato" role="tabpanel">
                @includeIf('volontari-turni.partials._tab-volontariato', ['socio' => $socio])
            </div>
        @endif

        {{-- Tab Estratto conto (issue #61) --}}
        @if (isset($tabs['estratto-conto']))
            <div class="tab-pane fade {{ $tab === 'estratto-conto' ? 'show active' : '' }}" id="tab-estratto-conto" role="tabpanel">
                @include('soci.partials.estratto-conto', ['socio' => $socio])
            </div>
        @endif

        {{-- Tab Storico --}}
        <div class="tab-pane fade {{ $tab === 'storico' ? 'show active' : '' }}" id="tab-storico" role="tabpanel">
            @if ($socio->storicoAttivita->isEmpty())
                <p class="text-muted">Nessuna attività registrata.</p>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($socio->storicoAttivita as $attivita)
                        <li class="list-group-item px-0">
                            <div class="d-flex justify-content-between">
                                <strong>{{ $attivita->tipo_attivita }}</strong>
                                <span class="text-muted small">{{ \App\Support\OraItaliana::di($attivita->data_attivita)?->format('d/m/Y H:i') }}</span>
                            </div>
                            <div>{{ $attivita->descrizione }}</div>
                            @if ($attivita->utente)
                                <div class="text-muted small">Eseguito da: {{ $attivita->utente->email }}</div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- Finestre delle quote: una volta sola, fuori dai tab --}}
    @if ($vedeQuote)
        @include('quote.partials.modali', ['socioFisso' => $socio])
    @endif
@endsection

@can('update', $socio)
@push('scripts')
<script @cspNonce>
(function () {
    // Foto del socio (issue #48): anteprima del ritaglio 4:5 e riduzione lato
    // client sopra i 5 MB o per i formati non accettati (scatto dal telefono,
    // partials/scatta-foto). Il ritaglio vero lo fa il server.
    var input = document.getElementById('foto');
    var box = document.getElementById('fotoAnteprimaBox');
    var canvas = document.getElementById('fotoAnteprima');
    if (!input || !canvas) return;

    var MAX_BYTE = 5 * 1024 * 1024;
    var LATO_MAX = 2400;

    function impostaFile(file) {
        if (typeof DataTransfer === 'undefined') return false;
        var dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
        return true;
    }

    function anteprima(bitmap) {
        var ctx = canvas.getContext('2d');
        var rapporto = 4 / 5;
        var w = bitmap.width, h = bitmap.height, rw, rh;
        if (w / h > rapporto) { rh = h; rw = Math.round(h * rapporto); } else { rw = w; rh = Math.round(w / rapporto); }
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(bitmap, Math.round((w - rw) / 2), Math.round((h - rh) / 2), rw, rh, 0, 0, canvas.width, canvas.height);
        box.classList.remove('d-none');
    }

    function riduci(bitmap, nome) {
        var scala = Math.min(1, LATO_MAX / Math.max(bitmap.width, bitmap.height));
        var c = document.createElement('canvas');
        c.width = Math.round(bitmap.width * scala);
        c.height = Math.round(bitmap.height * scala);
        c.getContext('2d').drawImage(bitmap, 0, 0, c.width, c.height);
        return new Promise(function (resolve) {
            c.toBlob(function (blob) {
                resolve(blob ? new File([blob], (nome || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : null);
            }, 'image/jpeg', 0.9);
        });
    }

    function gestisci(file) {
        if (!file || typeof createImageBitmap !== 'function') {
            return;
        }
        createImageBitmap(file).then(function (bitmap) {
            anteprima(bitmap);
            if (file.size > MAX_BYTE || !/^image\/(jpeg|png|webp)$/.test(file.type)) {
                return riduci(bitmap, file.name).then(function (ridotto) { if (ridotto) impostaFile(ridotto); });
            }
        }).catch(function () {
            box.classList.add('d-none');
        });
    }

    input.addEventListener('change', function () { gestisci(input.files[0]); });
})();
</script>
@endpush
@endcan
