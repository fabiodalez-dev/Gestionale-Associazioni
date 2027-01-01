{{-- Tab Sport della scheda socio (modalità ASD/SSD, issue #83): corsi e carnet --}}
@php
    $iscrizioniSocio = $socio->iscrizioniCorso()->with(['corso' => fn ($q) => $q->withTrashed(), 'piano' => fn ($q) => $q->withTrashed(), 'quota', 'quote', 'servizi', 'periodiScelti'])->latest('data_iscrizione')->get();
    $carnetSocio = $socio->carnet()->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome', 'deleted_at')])->orderByRaw("CASE WHEN stato = 'attivo' THEN 0 ELSE 1 END")->orderByDesc('data_acquisto')->get();
    // Chi non è stato ammesso non si iscrive e non compra: restano da vedere le righe che ha già
    $ammesso = $socio->stato !== \App\Models\Socio::STATO_NON_AMMESSO;
    $puoIscrivere = $ammesso && (auth()->user()?->can('create', \App\Models\IscrizioneCorso::class) ?? false);
    $corsiAperti = $puoIscrivere
        ? \App\Models\Corso::query()->where('stato', '!=', \App\Models\Corso::STATO_ARCHIVIATO)->whereNotIn('id', $iscrizioniSocio->pluck('corso_id'))->orderBy('nome')->get(['id', 'nome', 'tipo'])
        : collect();
    $pianiAttivi = \App\Models\PianoAbbonamento::query()->where('attivo', true)->with('corso:id,nome')->orderBy('nome')->get();
    $pianiCarnet = $pianiAttivi->filter(fn ($p) => $ammesso && $p->isCarnet());
    // Servizi opzionali (fase 7) dei corsi aperti, raggruppati per corso
    $serviziAperti = $corsiAperti->isNotEmpty()
        ? \App\Models\ServizioCorso::query()->whereIn('corso_id', $corsiAperti->pluck('id'))->where('attivo', true)->orderBy('nome')->get()->groupBy('corso_id')
        : collect();
    $serviziScelti = (array) old('servizi', []);
    // Periodi datati dei centri estivi aperti, raggruppati per corso
    $periodiAperti = $corsiAperti->isNotEmpty()
        ? \App\Models\PeriodoCorso::query()->whereIn('corso_id', $corsiAperti->pluck('id'))->orderBy('data_inizio')->orderBy('nome')->get()->groupBy('corso_id')
        : collect();
    $periodiSceltiForm = (array) old('periodi_scelti', []);
    $erroriIscrizione = old('_form') === 'iscrizione_corso' && $errors->any();
    $erroriCarnet = old('_form') === 'carnet' && $errors->any();
    $badgeIscrizione = [
        \App\Models\IscrizioneCorso::STATO_ATTIVA => 'bg-success',
        \App\Models\IscrizioneCorso::STATO_SOSPESA => 'bg-warning',
        \App\Models\IscrizioneCorso::STATO_LISTA_ATTESA => 'bg-info',
        \App\Models\IscrizioneCorso::STATO_IN_APPROVAZIONE => 'bg-warning',
        \App\Models\IscrizioneCorso::STATO_RITIRATA => 'bg-secondary',
    ];
@endphp

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 {{ $separato ? 'mt-5' : '' }}">
    <h5 class="mb-0">Corsi e carnet</h5>
    <div class="d-flex gap-2">
        @if ($puoIscrivere && $corsiAperti->isNotEmpty())
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="collapse" data-bs-target="#nuova-iscrizione-corso" aria-expanded="{{ $erroriIscrizione ? 'true' : 'false' }}" aria-controls="nuova-iscrizione-corso">
                <i class="bi bi-plus-lg me-1"></i>Iscrivi a un corso
            </button>
        @endif
        @if ($pianiCarnet->isNotEmpty())
            @can('create', \App\Models\Carnet::class)
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#nuovo-carnet" aria-expanded="{{ $erroriCarnet ? 'true' : 'false' }}" aria-controls="nuovo-carnet">
                    <i class="bi bi-ticket-perforated me-1"></i>Nuovo carnet
                </button>
            @endcan
        @endif
    </div>
</div>
<p class="text-muted small">Le quote di corsi e carnet non sono quote associative: non rinnovano la tessera e non rendono il socio in regola.</p>

@if ($erroriIscrizione || $erroriCarnet)
    <div class="alert alert-danger py-2" role="alert">
        @foreach ($errors->all() as $messaggio)
            <div>{{ $messaggio }}</div>
        @endforeach
    </div>
@endif

@if ($puoIscrivere && $corsiAperti->isNotEmpty())
    <div class="collapse {{ $erroriIscrizione ? 'show' : '' }} mb-4" id="nuova-iscrizione-corso">
        <form method="POST" action="{{ route('soci.iscrizioni-corso.store', $socio) }}" class="row g-2 border rounded p-3">
            @csrf
            <input type="hidden" name="_form" value="iscrizione_corso">
            <div class="col-md-4">
                <label class="form-label" for="ic-corso">Corso</label>
                <select class="form-select" id="ic-corso" name="corso_id" required>
                    @foreach ($corsiAperti as $corso)
                        <option value="{{ $corso->id }}" @selected(old('corso_id') === $corso->id)>{{ $corso->nome }}{{ $corso->tipo === \App\Models\Corso::TIPO_CENTRO_ESTIVO ? ' (centro estivo)' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ic-piano">Piano</label>
                <select class="form-select" id="ic-piano" name="piano_id">
                    <option value="">Nessuno (senza quota)</option>
                    @foreach ($pianiAttivi as $piano)
                        <option value="{{ $piano->id }}" @selected(old('piano_id') === $piano->id)>{{ $piano->etichetta() }}{{ $piano->corso ? ' · '.$piano->corso->nome : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="ic-inizio">Dal</label>
                <input type="date" class="form-control" id="ic-inizio" name="data_inizio" value="{{ old('data_inizio') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="ic-periodi">Periodi</label>
                <input type="number" class="form-control" id="ic-periodi" name="periodi" min="1" max="52" value="{{ old('periodi', 1) }}">
            </div>
            @if ($periodiAperti->isNotEmpty())
                <div class="col-12">
                    <fieldset data-periodi-corso>
                        <legend class="form-label fs-6 mb-1">Periodi del centro estivo</legend>
                        <div class="form-text mt-0 mb-2">Per i centri estivi con periodi: scegli le settimane (o i turni), anche non di seguito, e lascia vuoto il piano. La quota è la somma dei periodi più i servizi; se un periodo è al completo l'iscrizione va in lista d'attesa.</div>
                        @foreach ($corsiAperti as $corso)
                            @continue(! $periodiAperti->has($corso->id))
                            <div class="mb-1">
                                <span class="small fw-semibold me-2">{{ $corso->nome }}:</span>
                                @foreach ($periodiAperti[$corso->id] as $periodo)
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" name="periodi_scelti[]" id="ic-periodo-{{ $periodo->id }}" value="{{ $periodo->id }}" @checked(in_array($periodo->id, $periodiSceltiForm, true))>
                                        <label class="form-check-label" for="ic-periodo-{{ $periodo->id }}">{{ $periodo->etichetta() }}</label>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </fieldset>
                </div>
            @endif
            @if ($serviziAperti->isNotEmpty())
                <div class="col-12">
                    <fieldset data-servizi-corso>
                        <legend class="form-label fs-6 mb-1">Servizi opzionali</legend>
                        <div class="form-text mt-0 mb-2">Valgono solo quelli del corso scelto; si aggiungono alla quota (a periodo: per il numero di periodi).</div>
                        @foreach ($corsiAperti as $corso)
                            @continue(! $serviziAperti->has($corso->id))
                            <div class="mb-1">
                                <span class="small fw-semibold me-2">{{ $corso->nome }}:</span>
                                @foreach ($serviziAperti[$corso->id] as $servizio)
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" name="servizi[]" id="ic-servizio-{{ $servizio->id }}" value="{{ $servizio->id }}" @checked(in_array($servizio->id, $serviziScelti, true))>
                                        <label class="form-check-label" for="ic-servizio-{{ $servizio->id }}">{{ $servizio->etichetta() }}</label>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </fieldset>
                </div>
            @endif
            <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                <div class="form-check">
                    <input type="hidden" name="genera_quota" value="0">
                    <input class="form-check-input" type="checkbox" id="ic-quota" name="genera_quota" value="1" @checked(old('genera_quota', '1') === '1')>
                    <label class="form-check-label" for="ic-quota">Crea la quota del piano e dei servizi</label>
                </div>
                <div class="form-text m-0">Periodi: quante volte il piano (es. 3 settimane di centro estivo); con i piani al mese o a trimestre si paga ogni periodo fino alla fine del corso. Oltre i posti l'iscrizione va in lista d'attesa.</div>
                <button type="submit" class="btn btn-primary btn-sm ms-auto">Iscrivi</button>
            </div>
        </form>
    </div>
@endif

@if ($pianiCarnet->isNotEmpty())
    @can('create', \App\Models\Carnet::class)
        <div class="collapse {{ $erroriCarnet ? 'show' : '' }} mb-4" id="nuovo-carnet">
            <form method="POST" action="{{ route('soci.carnet.store', $socio) }}" class="row g-2 border rounded p-3">
                @csrf
                <input type="hidden" name="_form" value="carnet">
                <div class="col-md-6">
                    <label class="form-label" for="carnet-piano">Carnet</label>
                    <select class="form-select" id="carnet-piano" name="piano_id" required>
                        @foreach ($pianiCarnet as $piano)
                            <option value="{{ $piano->id }}" @selected(old('piano_id') === $piano->id)>{{ $piano->etichetta() }}{{ $piano->corso ? ' · '.$piano->corso->nome : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="carnet-data">Data di acquisto</label>
                    <input type="date" class="form-control" id="carnet-data" name="data_acquisto" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ old('data_acquisto', \App\Support\OraItaliana::oggi()->toDateString()) }}">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input type="hidden" name="genera_quota" value="0">
                        <input class="form-check-input" type="checkbox" id="carnet-quota" name="genera_quota" value="1" @checked(old('genera_quota', '1') === '1')>
                        <label class="form-check-label" for="carnet-quota">Crea la quota</label>
                    </div>
                </div>
                <div class="col-12 text-end">
                    <button type="submit" class="btn btn-primary btn-sm">Registra il carnet</button>
                </div>
            </form>
        </div>
    @endcan
@endif

<h6 class="mt-3">Corsi</h6>
@if ($iscrizioniSocio->isEmpty())
    <p class="text-muted">Nessuna iscrizione ai corsi.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Corso</th><th>Piano</th><th>Periodo</th><th>Quota</th><th>Stato</th></tr></thead>
            <tbody>
                @foreach ($iscrizioniSocio as $iscrizione)
                    <tr>
                        <td>
                            @if ($iscrizione->corso && ! $iscrizione->corso->trashed())
                                <a href="{{ route('corsi.show', $iscrizione->corso) }}">{{ $iscrizione->corso->nome }}</a>
                            @else
                                {{ $iscrizione->corso?->nome ?? '—' }}
                            @endif
                        </td>
                        <td>
                            {{ $iscrizione->piano?->nome ?? '—' }}
                            @if ($iscrizione->periodiScelti->isNotEmpty())
                                <div class="small text-muted" data-periodi-iscrizione>{{ $iscrizione->periodiScelti->map(fn ($p) => $p->etichetta())->implode(', ') }}</div>
                            @endif
                            @if ($iscrizione->servizi->isNotEmpty())
                                <div class="small text-muted" data-servizi-iscrizione>+ {{ $iscrizione->servizi->pluck('nome')->implode(', ') }}</div>
                            @endif
                        </td>
                        <td class="text-nowrap small">{{ $iscrizione->data_inizio?->format('d/m/Y') ?? '…' }} – {{ $iscrizione->data_fine?->format('d/m/Y') ?? '…' }}</td>
                        <td class="text-nowrap">
                            @include('asd.corsi._quota-iscrizione')
                        </td>
                        <td><span class="badge {{ $badgeIscrizione[$iscrizione->stato] ?? 'bg-secondary' }}">{{ $iscrizione->etichettaStato() }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<h6 class="mt-3">Carnet</h6>
@if ($carnetSocio->isEmpty())
    <p class="text-muted">Nessun carnet.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Carnet</th><th class="text-end">Ingressi</th><th>Scadenza</th><th>Stato</th></tr></thead>
            <tbody>
                @foreach ($carnetSocio as $c)
                    <tr>
                        <td>
                            <a href="{{ route('carnet.show', $c) }}">{{ $c->nome }}</a>
                            <span class="small text-muted">{{ $c->corso_id === null ? 'tutti i corsi' : ($c->corso?->nome ?? 'corso eliminato') }}</span>
                        </td>
                        <td class="text-end text-nowrap">{{ $c->ingressi_residui }} / {{ $c->ingressi_totali }}</td>
                        <td class="text-nowrap">{{ $c->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                        <td>@include('asd.carnet._badge', ['carnet' => $c])</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
