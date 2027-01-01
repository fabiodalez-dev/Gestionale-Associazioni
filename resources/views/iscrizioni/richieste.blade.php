@extends('layouts.app')

@section('title', 'Richieste iscrizione - '.session('app_name', config('app.name')))

@php
    use App\Models\RichiestaIscrizione;
    use App\Services\Iscrizioni\FormIscrizioneService;

    /**
     * Render leggibile dello snapshot dati_form: etichette italiane per i
     * campi standard, nome reale per i campi personalizzati (custom_field).
     */
    $righeDatiForm = function (?array $datiForm) use ($nomiCampi): array {
        $righe = [];

        foreach ($datiForm ?? [] as $campo => $valore) {
            if ($campo === 'custom_field') {
                foreach (is_array($valore) ? $valore : [] as $campoId => $valoreCustom) {
                    if (is_scalar($valoreCustom) && trim((string) $valoreCustom) !== '') {
                        $righe[$nomiCampi[$campoId] ?? 'Campo personalizzato'] = (string) $valoreCustom;
                    }
                }

                continue;
            }

            if (is_scalar($valore) && trim((string) $valore) !== '') {
                $righe[FormIscrizioneService::LABELS[$campo] ?? ucfirst(str_replace('_', ' ', $campo))] = (string) $valore;
            }
        }

        return $righe;
    };
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-person-plus me-2"></i>Richieste iscrizione</h1>
            <p class="text-muted mb-0">Richieste inviate dal modulo di iscrizione del sito e domande presentate su carta.</p>
        </div>
        <a href="{{ Route::has('soci.index') ? route('soci.index') : '#' }}" class="btn btn-outline-secondary">
            <i class="bi bi-people me-1"></i>Vai ai soci
        </a>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <i class="bi bi-exclamation-triangle me-1"></i>{{ $errors->first() }}
        </div>
    @endif

    {{-- ── Richieste in attesa ─────────────────────────────────────────── --}}
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="fw-semibold"><i class="bi bi-hourglass-split me-1"></i>In attesa di approvazione</span>
            <span class="badge {{ $pendenti->isEmpty() ? 'bg-secondary' : 'bg-warning text-dark' }}">{{ $pendenti->count() }}</span>
        </div>
        {{-- Più domande in una sola delibera del direttivo --}}
        @if ($portaInSeduta && $direttivi->isNotEmpty())
            <form method="POST" action="{{ route('richieste-iscrizione.seduta') }}" id="formSeduta" class="card-body border-bottom">
                @csrf
                <label class="form-label" for="sedutaRiunione">Porta le domande scelte in una riunione del direttivo</label>
                <div class="d-flex flex-wrap gap-2">
                    <select name="riunione_id" id="sedutaRiunione" class="form-select w-auto mw-100" required>
                        @foreach ($direttivi as $direttivo)
                            <option value="{{ $direttivo->id }}" @selected(old('riunione_id') === $direttivo->id)>{{ $direttivo->data_ora->format('d/m/Y') }} — {{ \Illuminate\Support\Str::limit($direttivo->titolo, 60) }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-outline-primary">Porta in seduta</button>
                </div>
                <div class="form-text">Voti, delibera e allegato al verbale si fanno una volta sola nella pagina della riunione.</div>
            </form>
        @elseif ($portaInSeduta)
            <div class="card-body border-bottom small text-muted">Per decidere più domande con una sola delibera, prima crea una riunione del direttivo in <a href="{{ route('riunioni.index') }}">Riunioni e assemblee</a>.</div>
        @endif
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Persona</th>
                            <th>Dati inviati</th>
                            <th>Socio preiscritto</th>
                            <th>Ricevuta il</th>
                            <th class="text-end">Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($pendenti as $richiesta)
                            @php
                                $righe = $righeDatiForm($richiesta->dati_form);
                                $socio = $richiesta->socio;
                                $persona = $richiesta->account ?? $socio;
                                // Anagrafica dal socio preiscritto (fonte più completa), poi dallo snapshot del form
                                $scheda = array_filter([
                                    'Telefono' => $socio?->telefono ?? $righe['Telefono'] ?? null,
                                    'Data di nascita' => $socio?->data_nascita?->format('d/m/Y') ?? $righe['Data di nascita'] ?? null,
                                    'Codice fiscale' => $socio?->codice_fiscale ?? $righe['Codice fiscale'] ?? null,
                                    'Indirizzo' => trim(implode(' ', array_filter([$socio?->indirizzo ?? $righe['Indirizzo'] ?? null, $socio?->cap ?? null, $socio?->citta ?? $righe['Citta'] ?? $righe['Città'] ?? null, $socio?->provincia ? '('.$socio->provincia.')' : null]))) ?: null,
                                ], fn ($v) => filled($v));
                                $altriCampi = array_diff_key($righe, ['Telefono' => 1, 'Data di nascita' => 1, 'Codice fiscale' => 1, 'Indirizzo' => 1, 'Citta' => 1, 'Città' => 1]);
                                $seduta = $richiesta->sedute->first()?->seduta;
                            @endphp
                            <tr>
                                <td>
                                    @if ($portaInSeduta && $direttivi->isNotEmpty() && ! $seduta?->registrata())
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="checkbox" form="formSeduta" name="richieste[]" value="{{ $richiesta->id }}" id="seduta-{{ $richiesta->id }}">
                                            <label class="form-check-label small" for="seduta-{{ $richiesta->id }}">Per la seduta<span class="visually-hidden"> {{ $richiesta->nomeCandidato() }}</span></label>
                                        </div>
                                    @endif
                                    @if ($persona)
                                        <span class="fw-semibold">{{ $persona->cognome }} {{ $persona->nome }}</span>
                                        <div class="text-muted small">{{ $persona->email }}</div>
                                    @else
                                        <span class="text-muted fst-italic">Account eliminato</span>
                                    @endif
                                    @if ($seduta?->riunione)
                                        <div class="small text-muted"><i class="bi bi-calendar-check me-1"></i>In seduta il {{ $seduta->riunione->data_ora->format('d/m/Y') }}@can('view', $seduta->riunione): <a href="{{ route('riunioni.ammissioni', $seduta->riunione) }}">candidati e voti</a>@endcan</div>
                                    @endif
                                    @if ($richiesta->referral_codice)
                                        <div class="small text-muted"><i class="bi bi-people me-1"></i>Invitato da {{ $richiesta->socioReferente?->nome_completo ?? $richiesta->referral_codice }}</div>
                                    @endif
                                </td>
                                <td>
                                    {{-- I dati della persona si vedono subito: sono quelli su cui si decide --}}
                                    @if ($scheda === [] && $altriCampi === [])
                                        <span class="text-muted">Solo nome, cognome ed email</span>
                                    @else
                                        <dl class="row mb-0 small" style="min-width: 260px;">
                                            @foreach ($scheda + $altriCampi as $etichetta => $valore)
                                                <dt class="col-5 fw-normal text-muted">{{ $etichetta }}</dt>
                                                <dd class="col-7 mb-0">{{ $valore }}</dd>
                                            @endforeach
                                        </dl>
                                    @endif
                                    {{-- Modalità ASD/SSD (fase 5): firma e certificato inviati con il modulo --}}
                                    @php
                                        $firmaModulo = $socio ? ($allegati[$socio->id]['firma'] ?? null) : null;
                                        $certificatoModulo = $socio ? ($allegati[$socio->id]['certificato'] ?? null) : null;
                                    @endphp
                                    @if ($firmaModulo)
                                        <div class="small mt-2" data-firma-richiesta>
                                            <i class="bi bi-pen me-1" aria-hidden="true"></i>Firmato da {{ $firmaModulo->firmatario_nome }}
                                            ({{ \Illuminate\Support\Str::lower($firmaModulo->etichettaQualita()) }}) il {{ \App\Support\OraItaliana::di($firmaModulo->firmata_at)?->format('d/m/Y H:i') }}
                                            @if ($firmaModulo->modalita === \App\Models\FirmaModulo::MODALITA_DIGITATA)
                                                <span class="badge bg-light text-dark border" title="Firma data scrivendo il nome, senza il riquadro">Firma da tastiera</span>
                                            @endif
                                            @if ($firmaModulo->documento_socio_id)
                                                · <a href="{{ route('soci.documenti.download', [$socio, $firmaModulo->documento_socio_id]) }}">Scarica la firma</a>
                                            @endif
                                        </div>
                                    @endif
                                    @if ($certificatoModulo)
                                        <div class="small mt-1 d-flex flex-wrap align-items-center gap-1" data-certificato-richiesta>
                                            <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>Certificato medico {{ \Illuminate\Support\Str::lower((string) $certificatoModulo->etichettaSottotipo()) }},
                                            scade il {{ $certificatoModulo->data_scadenza?->format('d/m/Y') }}
                                            @if ($certificatoModulo->isVerificato())
                                                <span class="badge bg-success">Verificato</span>
                                            @else
                                                <span class="badge bg-info">Da verificare</span>
                                            @endif
                                            · <a href="{{ route('soci.documenti.download', [$socio, $certificatoModulo]) }}">Scarica</a>
                                            @if (! $certificatoModulo->isVerificato() && $asdAttiva)
                                                @can('create', \App\Models\DocumentoSocio::class)
                                                    <form method="POST" action="{{ route('certificati-medici.verifica', $certificatoModulo) }}" class="d-inline">
                                                        @csrf
                                                        <button type="submit" class="btn btn-link btn-sm p-0 align-baseline">Segna come verificato</button>
                                                    </form>
                                                @endcan
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    @if ($socio)
                                        <a href="{{ Route::has('soci.show') ? route('soci.show', $socio) : '#' }}">
                                            N. {{ $socio->numero_socio }}
                                        </a>
                                        <div class="text-muted small">{{ $socio->stato }}</div>
                                        <a href="{{ Route::has('soci.show') ? route('soci.show', $socio) : '#' }}" class="small">Scheda completa &rsaquo;</a>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                <td>
                                    {{ $richiesta->isCartacea() ? $richiesta->dataDomanda()?->format('d/m/Y') : $richiesta->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}
                                    @if ($richiesta->isCartacea())
                                        <div class="small text-muted"><i class="bi bi-file-earmark-text me-1"></i>Su carta</div>
                                    @endif
                                    @if ($entro = $richiesta->decidereEntro($iscrizioni?->giorni_decisione ?? 0))
                                        @php $mancano = (int) now('Europe/Rome')->startOfDay()->diffInDays($entro, false); @endphp
                                        <div><span class="badge {{ $mancano < 0 ? 'bg-danger' : ($mancano <= 10 ? 'bg-warning text-dark' : 'bg-light text-dark border') }}" title="Termine per decidere: {{ $entro->format('d/m/Y') }}">{{ $mancano < 0 ? 'Termine passato il '.$entro->format('d/m/Y') : ($mancano === 0 ? 'Scade oggi' : ($mancano === 1 ? 'Manca 1 giorno' : "Mancano {$mancano} giorni")) }}</span></div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm" role="group">
                                        <button type="button" class="btn btn-success btn-approva-richiesta"
                                                data-bs-toggle="modal" data-bs-target="#modalApprova"
                                                data-action="{{ route('richieste-iscrizione.approva', $richiesta) }}"
                                                data-nome="{{ $persona ? $persona->cognome.' '.$persona->nome : 'richiedente' }}">
                                            <i class="bi bi-check-lg me-1"></i>Approva
                                        </button>
                                        <button type="button" class="btn btn-outline-danger btn-rifiuta-richiesta"
                                                data-bs-toggle="modal" data-bs-target="#modalRifiuta"
                                                data-action="{{ route('richieste-iscrizione.rifiuta', $richiesta) }}"
                                                data-conserva="{{ $richiesta->isCartacea() ? 1 : 0 }}" data-solo-conserva="{{ $richiesta->puoEliminareScheda(auth()->user()) ? 0 : 1 }}"
                                                data-nome="{{ $persona ? $persona->cognome.' '.$persona->nome : 'richiedente' }}">
                                            <i class="bi bi-x-lg me-1"></i>Rifiuta
                                        </button>
                                    </div>
                                    @can('gestisci', $richiesta)
                                        <div class="d-flex flex-wrap justify-content-end gap-1 mt-1">@include('api-v1._avvia-azioni', ['azioni' => $azioniEsterne, 'da' => 'iscrizione', 'risorsa' => $richiesta, 'su' => 'questa domanda'])</div>
                                    @endcan
                                    @if ($richiesta->isCartacea() && $richiesta->sedute->isEmpty())
                                        <form method="POST" action="{{ route('richieste-iscrizione.cartacee.togli', $richiesta) }}" data-conferma="Togliere questa domanda? La scheda resta «In Attesa».">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-link btn-sm px-0">Registrata per errore<span class="visually-hidden">: togli la domanda di {{ $richiesta->nomeCandidato() }}</span></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center py-5 text-muted">
                                    <i class="bi bi-inbox d-block mb-2" style="font-size: 2rem;"></i>
                                    Nessuna richiesta in attesa.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- ── Domande su carta (#260) ─────────────────────────────────────── --}}
    @if ($schedeSenzaDomanda->isNotEmpty())
        <details class="card mb-4" @if ($errors->has('date.*')) open @endif>
            <summary class="card-header fw-semibold"><i class="bi bi-file-earmark-text me-1"></i>Domande presentate su carta <span class="badge bg-secondary ms-1">{{ $schedeSenzaDomanda->count() }}</span></summary>
            <form method="POST" action="{{ route('richieste-iscrizione.cartacee') }}" id="cartacee">
                @csrf
                <div class="card-body border-bottom small text-muted">
                    Qui ci sono le schede «In Attesa» senza una domanda, per esempio quelle inserite a mano. Scrivi la data che c'è sul foglio firmato, solo per chi l'ha presentato: la domanda entra fra quelle da decidere e puoi portarla in seduta con le altre. L'email non serve.
                </div>
                <ul class="list-group list-group-flush">
                    @foreach ($schedeSenzaDomanda as $scheda)
                        <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                            <div class="me-auto">
                                <a href="{{ route('soci.show', $scheda) }}">{{ $scheda->cognome }} {{ $scheda->nome }}</a>
                                <span class="small text-muted d-block">N. {{ $scheda->numero_socio }} · {{ $scheda->tipoSocio?->nome ?? 'Tipo di socio non indicato' }} · scheda del {{ $scheda->created_at?->timezone('Europe/Rome')->format('d/m/Y') }}</span>
                            </div>
                            <div>
                                <label class="form-label small mb-1" for="cartacea-{{ $scheda->id }}">Data della domanda<span class="visually-hidden"> di {{ $scheda->nome_completo }}</span></label>
                                <input type="date" class="form-control @error('date.'.$scheda->id) is-invalid @enderror" id="cartacea-{{ $scheda->id }}" name="date[{{ $scheda->id }}]" value="{{ old('date.'.$scheda->id) }}" max="{{ now('Europe/Rome')->toDateString() }}">
                                @error('date.'.$scheda->id)<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </li>
                    @endforeach
                </ul>
                <div class="card-footer"><button type="submit" class="btn btn-outline-primary">Registra le domande</button></div>
            </form>
        </details>
    @endif

    {{-- ── Storico ────────────────────────────────────────────────────── --}}
    <div class="card">
        <div class="card-header fw-semibold"><i class="bi bi-clock-history me-1"></i>Storico richieste gestite</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Richiedente</th>
                            <th>Esito</th>
                            <th>Gestita da</th>
                            <th>Gestita il</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($storico as $richiesta)
                            <tr>
                                <td>
                                    @if ($richiesta->account)
                                        {{ $richiesta->account->cognome }} {{ $richiesta->account->nome }}
                                        <div class="text-muted small">{{ $richiesta->account->email }}</div>
                                    @elseif (filled($richiesta->dati_form['cognome'] ?? null) || filled($richiesta->dati_form['email'] ?? null))
                                        {{-- Domanda inviata senza account --}}
                                        {{ $richiesta->dati_form['cognome'] ?? '' }} {{ $richiesta->dati_form['nome'] ?? '' }}
                                        <div class="text-muted small">{{ $richiesta->dati_form['email'] ?? '' }}</div>
                                    @elseif ($richiesta->socio)
                                        {{ $richiesta->socio->cognome }} {{ $richiesta->socio->nome }}
                                    @else
                                        <span class="text-muted fst-italic">Account eliminato</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($richiesta->stato === RichiestaIscrizione::STATO_APPROVATA)
                                        <span class="badge bg-success">Approvata</span>
                                        @if ($richiesta->socio)
                                            <span class="text-muted small d-block">Socio n. {{ $richiesta->socio->numero_socio }}</span>
                                        @endif
                                        @if (filled($richiesta->delibera_numero))
                                            <span class="text-muted small d-block">
                                                Delibera n. {{ $richiesta->delibera_numero }}@if ($richiesta->delibera_data) del {{ $richiesta->delibera_data->format('d/m/Y') }}@endif
                                            </span>
                                        @endif
                                    @else
                                        <span class="badge {{ $richiesta->isUnita() ? 'bg-secondary' : 'bg-danger' }}">{{ $richiesta->isUnita() ? 'Chiusa' : 'Rifiutata' }}</span>
                                        @if (filled($richiesta->motivo_rifiuto))
                                            <span class="text-muted small d-block">{{ $richiesta->motivo_rifiuto }}</span>
                                        @endif
                                        @if ($richiesta->socio)
                                            <a href="{{ route('soci.show', $richiesta->socio) }}" class="small d-block">Scheda conservata ({{ $richiesta->socio->stato }})</a>
                                        @endif
                                        @include('iscrizioni._ricorso', ['richiesta' => $richiesta, 'assemblee' => $assemblee])
                                    @endif
                                    @if ($richiesta->esitoDaComunicare())
                                        <span class="text-muted small d-block">Non ha un'email: l'esito va comunicato a mano.</span>
                                    @endif
                                </td>
                                <td>
                                    {{-- gestita_da null = approvazione automatica (modalità diretta) --}}
                                    @if ($richiesta->gestore)
                                        {{ $richiesta->gestore->nome_completo }}
                                    @elseif ($richiesta->isUnita())
                                        Unione di due schede
                                    @elseif ($richiesta->stato === RichiestaIscrizione::STATO_RIFIUTATA)
                                        Cancellazione dell'account
                                    @else
                                        Iscrizione diretta
                                    @endif
                                </td>
                                <td>{{ \App\Support\OraItaliana::di($richiesta->gestita_at)?->format('d/m/Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center py-4 text-muted">Nessuna richiesta gestita finora.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if ($storico->hasPages())
            <div class="card-footer bg-white">
                {{ $storico->links() }}
            </div>
        @endif
    </div>

    {{-- ── Modale: approva ────────────────────────────────────────────── --}}
    <div class="modal fade" id="modalApprova" tabindex="-1" aria-labelledby="modalApprovaLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="#" class="modal-content" id="formApprova">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="modalApprovaLabel"><i class="bi bi-check-circle me-1"></i>Approva richiesta</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    @php
                        $annoSociale = \App\Services\Tessere\AnnoSociale::delTenant();
                        // Anno scritto accanto a tessera e quota: segue la scelta (#268)
                        $annoQuota = $annoSociale->etichetta((int) old('anno_tesseramento', $annoSociale->inCorso()));
                    @endphp
                    <p>Approvare la richiesta di <strong data-ruolo="nome-richiedente">…</strong>?</p>
                    <p class="text-muted small mb-3">
                        Il socio preiscritto diventa <strong>Attivo</strong> e l'account del sito viene collegato.
                    </p>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="genera_tessera" name="genera_tessera" value="1" @checked(old('genera_tessera'))>
                        <label class="form-check-label" for="genera_tessera">
                            <span data-testo-anno="Genera subito la tessera {anno}">Genera subito la tessera {{ $annoQuota }}</span>
                        </label>
                    </div>
                    <div class="form-check">
                        <input type="hidden" name="genera_quota" value="0">
                        <input class="form-check-input" type="checkbox" id="genera_quota" name="genera_quota" value="1" @checked(old('genera_quota', '1'))>
                        <label class="form-check-label" for="genera_quota">
                            <span data-testo-anno="Genera la quota associativa {anno} (da pagare)">Genera la quota associativa {{ $annoQuota }} (da pagare)</span>
                            <span class="text-muted d-block small">Importo dal tipo socio o dall'associazione; se non configurato la quota non viene creata. Il link di pagamento viene incluso nell'email di benvenuto.</span>
                        </label>
                    </div>
                    {{-- Delibera di ammissione opzionale (f.14): finisce nel libro soci --}}
                    <div class="row">
                        <div class="col-md-6">
                            <label for="approva_delibera_numero" class="form-label small mb-1">Delibera di ammissione n. <span class="text-muted">(opzionale)</span></label>
                            <input type="text" class="form-control form-control-sm" id="approva_delibera_numero"
                                   name="delibera_numero" maxlength="50" value="{{ old('delibera_numero') }}" placeholder="es. 12/2026">
                        </div>
                        <div class="col-md-6">
                            <label for="approva_delibera_data" class="form-label small mb-1">Data delibera</label>
                            <input type="date" class="form-control form-control-sm" id="approva_delibera_data"
                                   name="delibera_data" value="{{ old('delibera_data') }}" max="{{ now('Europe/Rome')->toDateString() }}">
                        </div>
                        <div class="col-12 mt-3">
                            @include('iscrizioni._anno-delibera', ['data' => old('delibera_data'), 'creaQuota' => (bool) old('genera_quota', '1')])
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-check-lg me-1"></i>Approva</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ── Modale: rifiuta (motivo obbligatorio) ──────────────────────── --}}
    <div class="modal fade" id="modalRifiuta" tabindex="-1" aria-labelledby="modalRifiutaLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="#" class="modal-content" id="formRifiuta">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="modalRifiutaLabel"><i class="bi bi-x-circle me-1"></i>Rifiuta richiesta</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <p>Rifiutare la richiesta di <strong data-ruolo="nome-richiedente">…</strong>?</p>
                    <div class="mb-3">
                        @include('iscrizioni._scheda-respinto', ['id' => 'rifiuta_conserva', 'campo' => 'conserva', 'conserva' => (bool) old('conserva')])
                    </div>
                    <p class="text-muted small">Se la persona ha un account sul sito, l'account resta.</p>
                    @if (($iscrizioni?->ricorso_giorni ?? 0) > 0)
                        <p class="small text-muted">L'email spiega che il richiedente ha {{ $iscrizioni->ricorso_giorni }} giorni per chiedere la decisione dell'assemblea.</p>
                    @endif
                    <div class="mb-2">
                        <label for="motivo_rifiuto" class="form-label">Motivo del rifiuto <span class="text-danger">*</span></label>
                        <textarea class="form-control @error('motivo') is-invalid @enderror" id="motivo_rifiuto"
                                  name="motivo" rows="3" maxlength="255" required
                                  placeholder="Il motivo viene comunicato al richiedente via email, se ne ha una.">{{ old('motivo') }}</textarea>
                        @error('motivo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-danger"><i class="bi bi-x-lg me-1"></i>Rifiuta</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/anno-delibera.js') }}"></script>
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', function () {
            // Le modali sono condivise: il bottone della riga imposta action e nome
            function collega(selettoreBottoni, idForm) {
                document.querySelectorAll(selettoreBottoni).forEach(function (bottone) {
                    bottone.addEventListener('click', function () {
                        var form = document.getElementById(idForm);
                        form.setAttribute('action', bottone.dataset.action);
                        form.querySelectorAll('[data-ruolo="nome-richiedente"]').forEach(function (el) {
                            el.textContent = bottone.dataset.nome;
                        });
                    });
                });
            }

            collega('.btn-approva-richiesta', 'formApprova');
            collega('.btn-rifiuta-richiesta', 'formRifiuta');
            // Le schede inserite a mano di solito si conservano, quelle nate dal sito no
            document.querySelectorAll('.btn-rifiuta-richiesta').forEach(function (bottone) {
                bottone.addEventListener('click', function () {
                    var scheda = document.getElementById('rifiuta_conserva');
                    scheda.options[0].disabled = bottone.dataset.soloConserva === '1';
                    scheda.value = bottone.dataset.conserva;
                });
            });
        });
    </script>
@endpush
