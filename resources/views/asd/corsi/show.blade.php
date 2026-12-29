@extends('layouts.app')

@section('title', $corso->nome.' - '.session('app_name', config('app.name')))

@section('content')
@php
    $puoModificare = auth()->user()?->can('update', $corso) ?? false;
    $puoCreareLezioni = $puoModificare && (auth()->user()?->can('create', \App\Models\Evento::class) ?? false);
    $badgeIscrizione = [
        \App\Models\IscrizioneCorso::STATO_ATTIVA => 'bg-success',
        \App\Models\IscrizioneCorso::STATO_SOSPESA => 'bg-warning',
        \App\Models\IscrizioneCorso::STATO_LISTA_ATTESA => 'bg-info',
        \App\Models\IscrizioneCorso::STATO_IN_APPROVAZIONE => 'bg-warning',
        \App\Models\IscrizioneCorso::STATO_RITIRATA => 'bg-secondary',
    ];
    $erroriLezioni = $errors->hasAny(['prima_lezione', 'ora_fine', 'fino_al', 'luogo', 'istruttore_id']);
    $puoVedereIstruttori = auth()->user()?->can('viewAny', \App\Models\Istruttore::class) ?? false;
    $erroriServizio = old('_form') === 'servizio' && $errors->any();
    $erroriPeriodo = old('_form') === 'periodo' && $errors->any();
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-start pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <div class="small text-muted"><a href="{{ route('corsi.index') }}">Corsi</a></div>
        <h1 class="h2 mb-1">{{ $corso->nome }}</h1>
        <div class="text-muted">
            {{ $corso->etichettaTipo() }}
            @if ($corso->disciplina) · {{ $corso->disciplina }} @endif
            @if ($corso->stagione) · {{ $annoSociale->nome() }} {{ $annoSociale->etichetta((int) $corso->stagione) }} @endif
            @if ($corso->sede) · {{ $corso->sede->nome }} @endif
            <span class="badge {{ $corso->stato === \App\Models\Corso::STATO_ATTIVO ? 'bg-success' : 'bg-secondary' }} ms-1">{{ $corso->etichettaStato() }}</span>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @include('email._scrivi-iscritti', ['tipo' => 'corso', 'record' => $corso])
        @if ($puoModificare)
            <a href="{{ route('corsi.attestati.index', $corso) }}" class="btn btn-outline-primary"><i class="bi bi-award me-1"></i>Attestati</a>
            <a href="{{ route('corsi.edit', $corso) }}" class="btn btn-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
        @endif
        @can('delete', $corso)
            <form method="POST" action="{{ route('corsi.destroy', $corso) }}" data-conferma="Eliminare il corso {{ $corso->nome }}? Lezioni, iscrizioni e carnet restano.">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
            </form>
        @endcan
    </div>
</div>

<dl class="row mb-4">
    <dt class="col-sm-3">Periodo</dt>
    <dd class="col-sm-9">
        @if ($corso->data_inizio || $corso->data_fine)
            {{ $corso->data_inizio?->format('d/m/Y') ?? '…' }} – {{ $corso->data_fine?->format('d/m/Y') ?? '…' }}
        @else
            —
        @endif
    </dd>
    <dt class="col-sm-3">Posti</dt>
    <dd class="col-sm-9">{{ $postiOccupati }} occupati{{ $corso->capienza ? ' su '.$corso->capienza : ', senza limite' }}</dd>
    @if ($corso->eta_min !== null || $corso->eta_max !== null)
        <dt class="col-sm-3">Età</dt>
        <dd class="col-sm-9">{{ $corso->eta_min ?? 0 }}–{{ $corso->eta_max ?? '…' }} anni</dd>
    @endif
    @if (\App\Support\ModalitaAsdAttiva::per($corso->associazione_id))
    <dt class="col-sm-3">Certificato richiesto</dt>
    <dd class="col-sm-9">{{ \App\Models\Corso::CERTIFICATI[$corso->certificato_richiesto] ?? $corso->certificato_richiesto }}</dd>
    @endif
    <dt class="col-sm-3">{{ \App\Support\ParolaDocente::in('Istruttori') }}</dt>
    <dd class="col-sm-9" data-istruttori-corso>
        @forelse ($istruttori as $istruttore)
            <span class="me-2">
                @if ($puoVedereIstruttori)
                    <a href="{{ route('istruttori.show', $istruttore) }}">{{ $istruttore->cognome }} {{ $istruttore->nome }}</a>
                @else
                    {{ $istruttore->cognome }} {{ $istruttore->nome }}
                @endif
            </span>
        @empty
            <span class="text-muted">Nessuno{{ $puoVedereIstruttori ? \App\Support\ParolaDocente::in(': si assegnano dalla scheda dell\'istruttore.') : '.' }}</span>
        @endforelse
    </dd>
    @if ($corso->descrizione)
        <dt class="col-sm-3">Descrizione</dt>
        <dd class="col-sm-9">{{ $corso->descrizione }}</dd>
    @endif
</dl>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <h2 class="h5 mb-0">Lezioni <span class="text-muted fw-normal">({{ $totaleLezioni }})</span></h2>
    @if ($puoCreareLezioni)
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#genera-lezioni" aria-expanded="{{ $erroriLezioni ? 'true' : 'false' }}" aria-controls="genera-lezioni">
            <i class="bi bi-calendar-plus me-1"></i>Genera lezioni
        </button>
    @endif
</div>
@if ($puoCreareLezioni)
    <div class="collapse {{ $erroriLezioni ? 'show' : '' }} mb-3" id="genera-lezioni">
        <form method="POST" action="{{ route('corsi.lezioni.store', $corso) }}" class="row g-2 border rounded p-3">
            @csrf
            <div class="col-md-4">
                <label class="form-label" for="lezioni-prima">Prima lezione</label>
                <input type="datetime-local" class="form-control @error('prima_lezione') is-invalid @enderror" id="lezioni-prima" name="prima_lezione" required value="{{ old('prima_lezione') }}">
                @error('prima_lezione')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-2">
                <label class="form-label" for="lezioni-fine">Ora di fine</label>
                <input type="time" class="form-control @error('ora_fine') is-invalid @enderror" id="lezioni-fine" name="ora_fine" required value="{{ old('ora_fine') }}">
                @error('ora_fine')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-3">
                <label class="form-label" for="lezioni-fino">Ogni settimana fino al</label>
                <input type="date" class="form-control @error('fino_al') is-invalid @enderror" id="lezioni-fino" name="fino_al" required value="{{ old('fino_al', $corso->data_fine?->toDateString()) }}">
                @error('fino_al')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-3">
                <label class="form-label" for="lezioni-luogo">Luogo</label>
                <input type="text" class="form-control @error('luogo') is-invalid @enderror" id="lezioni-luogo" name="luogo" maxlength="255" value="{{ old('luogo') }}">
                @error('luogo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            @if ($istruttori->isNotEmpty())
                <div class="col-md-4">
                    <label class="form-label" for="lezioni-istruttore">{{ \App\Support\ParolaDocente::in('Istruttore') }}</label>
                    <select class="form-select @error('istruttore_id') is-invalid @enderror" id="lezioni-istruttore" name="istruttore_id">
                        <option value="">{{ \App\Support\ParolaDocente::in('Tutti gli istruttori del corso') }}</option>
                        @foreach ($istruttori as $istruttore)
                            <option value="{{ $istruttore->id }}" @selected(old('istruttore_id') === $istruttore->id)>{{ $istruttore->cognome }} {{ $istruttore->nome }}</option>
                        @endforeach
                    </select>
                    @error('istruttore_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            @endif
            <div class="col-12">
                <div class="form-text mb-2">
                    Una serie per giorno e orario: per un corso il martedì e il giovedì genera due serie.
                    Le lezioni sono eventi riservati ai soci, senza prenotazioni; il check-in con la tessera scala il carnet.
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Genera</button>
            </div>
        </form>
    </div>
@endif
@if ($prossimeLezioni->isEmpty())
    <p class="text-muted">{{ $totaleLezioni > 0 ? 'Nessuna lezione in programma.' : 'Nessuna lezione: generale dal pulsante qui sopra.' }}</p>
@else
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle">
            <thead><tr><th>Prossime lezioni</th><th>Orario</th><th>Luogo</th><th>{{ \App\Support\ParolaDocente::in('Istruttore') }}</th><th class="text-end"></th></tr></thead>
            <tbody>
                @foreach ($prossimeLezioni as $lezione)
                    <tr>
                        <td class="text-nowrap">{{ $lezione->data_evento->translatedFormat('D d/m/Y') }} @include('eventi._badge-cambio', ['evento' => $lezione])</td>
                        <td class="text-nowrap">{{ $lezione->data_evento->format('H:i') }}{{ $lezione->data_fine ? '–'.$lezione->data_fine->format('H:i') : '' }}</td>
                        <td>{{ $lezione->luogo ?? '—' }}</td>
                        <td>
                            @if ($puoModificare && $istruttori->isNotEmpty())
                                <form method="POST" action="{{ route('corsi.lezioni.istruttore', [$corso, $lezione]) }}" class="d-inline-flex gap-1">
                                    @csrf
                                    @method('PUT')
                                    <label class="visually-hidden" for="istruttore-lezione-{{ $lezione->id }}">{{ \App\Support\ParolaDocente::in('Istruttore della lezione') }}</label>
                                    <select class="form-select form-select-sm" id="istruttore-lezione-{{ $lezione->id }}" name="istruttore_id">
                                        <option value="">Tutti</option>
                                        {{-- Istruttore della lezione non più assegnato al corso: resta visibile e selezionato --}}
                                        @if ($lezione->istruttore_id !== null && ! $istruttori->contains('id', $lezione->istruttore_id))
                                            <option value="{{ $lezione->istruttore_id }}" selected data-istruttore-conservato>{{ $lezione->istruttore ? $lezione->istruttore->cognome.' '.$lezione->istruttore->nome : \App\Support\ParolaDocente::in('Istruttore eliminato') }} (non più assegnato)</option>
                                        @endif
                                        @foreach ($istruttori as $istruttore)
                                            <option value="{{ $istruttore->id }}" @selected($lezione->istruttore_id === $istruttore->id)>{{ $istruttore->cognome }} {{ $istruttore->nome }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Salva</button>
                                </form>
                            @else
                                {{ $lezione->istruttore ? $lezione->istruttore->cognome.' '.$lezione->istruttore->nome : '—' }}
                            @endif
                        </td>
                        <td class="text-end">
                            @can('update', $lezione)
                                <a href="{{ route('eventi.cambio.show', $lezione) }}" class="btn btn-sm btn-outline-secondary">Annulla o rinvia</a>
                                <a href="{{ route('checkin-kiosk.show', $lezione) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-qr-code-scan me-1"></i>Kiosk</a>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<h2 class="h5">Iscritti <span class="text-muted fw-normal">({{ $iscrizioni->count() }})</span></h2>
<p class="text-muted small">Si iscrivono dalla scheda del socio, tab {{ \App\Support\ModalitaAsdAttiva::per($corso->associazione_id) ? 'Sport' : 'Corsi' }}, o da soli se accendi le iscrizioni online. Una richiesta da approvare diventa attiva o ritirata.</p>
@if ($iscrizioni->isEmpty())
    <p class="text-muted">Nessun iscritto.</p>
@else
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle">
            <thead>
                <tr>
                    <th>Socio</th>
                    <th>Piano</th>
                    <th>Periodo</th>
                    <th>Quota</th>
                    <th>Stato</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($iscrizioni as $iscrizione)
                    <tr>
                        <td>
                            @if ($iscrizione->socio)
                                <a href="{{ route('soci.show', [$iscrizione->socio, 'tab' => 'sport']) }}">{{ $iscrizione->socio->cognome }} {{ $iscrizione->socio->nome }}</a>
                                <span class="text-muted small">n. {{ $iscrizione->socio->numero_socio }}</span>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            {{ $iscrizione->piano?->nome ?? '—' }}
                            @if ($iscrizione->servizi->isNotEmpty())
                                <div class="small text-muted" data-servizi-iscrizione>+ {{ $iscrizione->servizi->pluck('nome')->implode(', ') }}</div>
                            @endif
                        </td>
                        <td class="small">
                            @if ($iscrizione->periodiScelti->isNotEmpty())
                                <div data-periodi-iscrizione>{{ $iscrizione->periodiScelti->map(fn ($p) => $p->etichetta())->implode(', ') }}</div>
                                @if ($periodi->isNotEmpty() && $iscrizione->stato !== \App\Models\IscrizioneCorso::STATO_RITIRATA)
                                    @can('update', $iscrizione)
                                        <details class="mt-1">
                                            <summary class="text-primary">Cambia periodi</summary>
                                            <form method="POST" action="{{ route('corsi.iscrizioni.periodi', [$corso, $iscrizione]) }}" class="mt-1">
                                                @csrf
                                                @method('PUT')
                                                @foreach ($periodi as $periodo)
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="periodi_scelti[]" id="ip-{{ $iscrizione->id }}-{{ $periodo->id }}" value="{{ $periodo->id }}" @checked($iscrizione->periodiScelti->contains('periodo_id', $periodo->id))>
                                                        <label class="form-check-label" for="ip-{{ $iscrizione->id }}-{{ $periodo->id }}">{{ $periodo->etichetta() }}</label>
                                                    </div>
                                                @endforeach
                                                <div class="form-text">Con una quota pagata si cambia solo a parità di totale.</div>
                                                <button type="submit" class="btn btn-sm btn-outline-primary mt-1">Salva i periodi</button>
                                            </form>
                                        </details>
                                    @endcan
                                @endif
                            @else
                                <span class="text-nowrap">{{ $iscrizione->data_inizio?->format('d/m/Y') ?? '…' }} – {{ $iscrizione->data_fine?->format('d/m/Y') ?? '…' }}</span>
                            @endif
                        </td>
                        <td class="text-nowrap">
                            @include('asd.corsi._quota-iscrizione')
                        </td>
                        <td>
                            <span class="badge {{ $badgeIscrizione[$iscrizione->stato] ?? 'bg-secondary' }}">{{ $iscrizione->etichettaStato() }}</span>
                            @if ($iscrizione->online)<div class="small text-muted">Online{{ $iscrizione->daPagareEntro() ? ', da pagare entro il '.$iscrizione->daPagareEntro()->format('d/m/Y') : '' }}</div>@endif
                        </td>
                        <td class="text-end text-nowrap">
                            @can('update', $iscrizione)
                                <form method="POST" action="{{ route('corsi.iscrizioni.update', [$corso, $iscrizione]) }}" class="d-inline-flex gap-1">
                                    @csrf
                                    @method('PUT')
                                    <label class="visually-hidden" for="stato-{{ $iscrizione->id }}">Stato</label>
                                    <select class="form-select form-select-sm" id="stato-{{ $iscrizione->id }}" name="stato">
                                        @foreach (\App\Models\IscrizioneCorso::STATI as $valore => $etichetta)
                                            @continue($valore === \App\Models\IscrizioneCorso::STATO_IN_APPROVAZIONE && $iscrizione->stato !== $valore)
                                            <option value="{{ $valore }}" @selected($iscrizione->stato === $valore)>{{ $etichetta }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Salva</button>
                                </form>
                            @endcan
                            @can('delete', $iscrizione)
                                <form method="POST" action="{{ route('corsi.iscrizioni.destroy', [$corso, $iscrizione]) }}" class="d-inline" data-conferma="Eliminare l'iscrizione inserita per errore? Se ha una quota, segnala invece come ritirata.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina l'iscrizione"><i class="bi bi-trash"></i></button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

@if ($corso->isCentroEstivo() || $periodi->isNotEmpty())
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2" id="periodi">
        <h2 class="h5 mb-0">Periodi</h2>
        @if ($puoModificare)
            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#nuovo-periodo" aria-expanded="{{ $erroriPeriodo ? 'true' : 'false' }}" aria-controls="nuovo-periodo">
                <i class="bi bi-plus-lg me-1"></i>Aggiungi un periodo
            </button>
        @endif
    </div>
    <p class="text-muted small">Settimane o turni del centro estivo, anche non di seguito, con il loro prezzo e i posti (vuoti = senza limite). All'iscrizione si scelgono i periodi; i posti si contano periodo per periodo. Le iscrizioni già fatte tengono date e prezzo del momento.</p>
    @if ($puoModificare)
        <div class="collapse {{ $erroriPeriodo ? 'show' : '' }} mb-3" id="nuovo-periodo">
            <form method="POST" action="{{ route('corsi.periodi.store', $corso) }}" class="row g-2 border rounded p-3">
                @csrf
                <input type="hidden" name="_form" value="periodo">
                @if ($erroriPeriodo)
                    <div class="col-12"><div class="alert alert-danger py-2 mb-0" role="alert">@foreach ($errors->all() as $messaggio)<div>{{ $messaggio }}</div>@endforeach</div></div>
                @endif
                <div class="col-md-3">
                    <label class="form-label" for="periodo-nome">Nome</label>
                    <input type="text" class="form-control" id="periodo-nome" name="nome" maxlength="150" required value="{{ $erroriPeriodo ? old('nome') : '' }}" placeholder="es. Settimana 1">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="periodo-dal">Dal</label>
                    <input type="date" class="form-control" id="periodo-dal" name="data_inizio" required value="{{ $erroriPeriodo ? old('data_inizio') : '' }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="periodo-al">Al</label>
                    <input type="date" class="form-control" id="periodo-al" name="data_fine" required value="{{ $erroriPeriodo ? old('data_fine') : '' }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="periodo-prezzo">Prezzo (€)</label>
                    <input type="number" class="form-control" id="periodo-prezzo" name="prezzo" min="0" step="0.01" required value="{{ $erroriPeriodo ? old('prezzo') : '' }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="periodo-posti">Posti</label>
                    <input type="number" class="form-control" id="periodo-posti" name="posti" min="1" max="10000" value="{{ $erroriPeriodo ? old('posti') : '' }}" placeholder="senza limite">
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Aggiungi</button>
                </div>
            </form>
        </div>
    @endif
    @if ($periodi->isEmpty())
        <p class="text-muted">Nessun periodo: le iscrizioni usano i piani (prezzo per il numero di periodi).</p>
    @else
        <div class="table-responsive mb-4">
            <table class="table table-sm align-middle">
                <thead><tr><th>Periodo</th><th>Date</th><th class="text-end">Prezzo</th><th class="text-end">Iscritti / posti</th>@if ($puoModificare)<th class="text-end">Azioni</th>@endif</tr></thead>
                <tbody>
                    @foreach ($periodi as $periodo)
                        <tr data-periodo="{{ $periodo->id }}">
                            <td>{{ $periodo->nome }}</td>
                            <td class="text-nowrap small">{{ $periodo->data_inizio->format('d/m/Y') }} – {{ $periodo->data_fine->format('d/m/Y') }}</td>
                            <td class="text-end text-nowrap">€ {{ number_format((float) $periodo->prezzo, 2, ',', '.') }}</td>
                            <td class="text-end text-nowrap">{{ $postiPeriodi[$periodo->id] ?? 0 }}{{ $periodo->posti !== null ? ' / '.$periodo->posti : ' (senza limite)' }}</td>
                            @if ($puoModificare)
                                <td class="text-end text-nowrap">
                                    <details class="d-inline-block text-start">
                                        <summary class="btn btn-sm btn-outline-secondary">Modifica</summary>
                                        <form method="POST" action="{{ route('corsi.periodi.update', [$corso, $periodo]) }}" class="border rounded p-2 mt-1">
                                            @csrf
                                            @method('PUT')
                                            <label class="form-label small mb-0" for="pm-nome-{{ $periodo->id }}">Nome</label>
                                            <input type="text" class="form-control form-control-sm mb-1" id="pm-nome-{{ $periodo->id }}" name="nome" maxlength="150" required value="{{ $periodo->nome }}">
                                            <label class="form-label small mb-0" for="pm-dal-{{ $periodo->id }}">Dal</label>
                                            <input type="date" class="form-control form-control-sm mb-1" id="pm-dal-{{ $periodo->id }}" name="data_inizio" required value="{{ $periodo->data_inizio->toDateString() }}">
                                            <label class="form-label small mb-0" for="pm-al-{{ $periodo->id }}">Al</label>
                                            <input type="date" class="form-control form-control-sm mb-1" id="pm-al-{{ $periodo->id }}" name="data_fine" required value="{{ $periodo->data_fine->toDateString() }}">
                                            <label class="form-label small mb-0" for="pm-prezzo-{{ $periodo->id }}">Prezzo (€)</label>
                                            <input type="number" class="form-control form-control-sm mb-1" id="pm-prezzo-{{ $periodo->id }}" name="prezzo" min="0" step="0.01" required value="{{ $periodo->prezzo }}">
                                            <label class="form-label small mb-0" for="pm-posti-{{ $periodo->id }}">Posti</label>
                                            <input type="number" class="form-control form-control-sm mb-2" id="pm-posti-{{ $periodo->id }}" name="posti" min="1" max="10000" value="{{ $periodo->posti }}" placeholder="senza limite">
                                            <button type="submit" class="btn btn-sm btn-primary">Salva</button>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('corsi.periodi.destroy', [$corso, $periodo]) }}" class="d-inline" data-conferma="Eliminare il periodo {{ $periodo->nome }}?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina il periodo {{ $periodo->nome }}"><i class="bi bi-trash"></i></button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2" id="servizi">
    <h2 class="h5 mb-0">Servizi opzionali</h2>
    @if ($puoModificare)
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#nuovo-servizio" aria-expanded="{{ $erroriServizio ? 'true' : 'false' }}" aria-controls="nuovo-servizio">
            <i class="bi bi-plus-lg me-1"></i>Aggiungi un servizio
        </button>
    @endif
</div>
<p class="text-muted small">Mensa, pre e post orario, trasporto…: si scelgono all'iscrizione e si aggiungono alla quota. Le iscrizioni già fatte tengono nome e prezzo del momento.</p>
@if ($puoModificare)
    <div class="collapse {{ $erroriServizio ? 'show' : '' }} mb-3" id="nuovo-servizio">
        <form method="POST" action="{{ route('corsi.servizi.store', $corso) }}" class="row g-2 border rounded p-3">
            @csrf
            <input type="hidden" name="_form" value="servizio">
            @if ($erroriServizio)
                <div class="col-12"><div class="alert alert-danger py-2 mb-0" role="alert">@foreach ($errors->all() as $messaggio)<div>{{ $messaggio }}</div>@endforeach</div></div>
            @endif
            <div class="col-md-5">
                <label class="form-label" for="servizio-nome">Nome</label>
                <input type="text" class="form-control" id="servizio-nome" name="nome" maxlength="150" required value="{{ $erroriServizio ? old('nome') : '' }}" placeholder="es. Mensa, Pre-orario 7:30">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="servizio-prezzo">Prezzo (€)</label>
                <input type="number" class="form-control" id="servizio-prezzo" name="prezzo" min="0" step="0.01" required value="{{ $erroriServizio ? old('prezzo') : '' }}">
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check mb-2">
                    <input type="hidden" name="per_periodo" value="0">
                    <input class="form-check-input" type="checkbox" id="servizio-periodo" name="per_periodo" value="1" @checked(! $erroriServizio || old('per_periodo') === '1')>
                    <label class="form-check-label" for="servizio-periodo">Prezzo per ogni periodo (es. a settimana)</label>
                </div>
            </div>
            <div class="col-12 text-end">
                <button type="submit" class="btn btn-primary btn-sm">Aggiungi</button>
            </div>
        </form>
    </div>
@endif
@if ($servizi->isEmpty())
    <p class="text-muted">Nessun servizio opzionale.</p>
@else
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle">
            <thead><tr><th>Servizio</th><th class="text-end">Prezzo</th><th>Stato</th>@if ($puoModificare)<th class="text-end">Azioni</th>@endif</tr></thead>
            <tbody>
                @foreach ($servizi as $servizio)
                    <tr class="{{ $servizio->attivo ? '' : 'text-muted' }}" data-servizio="{{ $servizio->id }}">
                        <td>{{ $servizio->nome }}</td>
                        <td class="text-end text-nowrap">€ {{ number_format((float) $servizio->prezzo, 2, ',', '.') }}{{ $servizio->per_periodo ? ' a periodo' : '' }}</td>
                        <td>@if ($servizio->attivo)<span class="badge bg-success">Proposto</span>@else<span class="badge bg-secondary">Non proposto</span>@endif</td>
                        @if ($puoModificare)
                            <td class="text-end text-nowrap">
                                <form method="POST" action="{{ route('corsi.servizi.update', [$corso, $servizio]) }}" class="d-inline">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="nome" value="{{ $servizio->nome }}">
                                    <input type="hidden" name="prezzo" value="{{ $servizio->prezzo }}">
                                    <input type="hidden" name="per_periodo" value="{{ $servizio->per_periodo ? 1 : 0 }}">
                                    <input type="hidden" name="attivo" value="{{ $servizio->attivo ? 0 : 1 }}">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $servizio->attivo ? 'Togli dal listino' : 'Riproponi' }}</button>
                                </form>
                                <form method="POST" action="{{ route('corsi.servizi.destroy', [$corso, $servizio]) }}" class="d-inline" data-conferma="Eliminare il servizio? Le iscrizioni già fatte lo mantengono.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina il servizio {{ $servizio->nome }}"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<div class="d-flex justify-content-between align-items-center mb-2">
    <h2 class="h5 mb-0">Piani</h2>
    @can('viewAny', \App\Models\PianoAbbonamento::class)
        <a href="{{ route('piani-abbonamento.index') }}" class="btn btn-sm btn-outline-secondary">Gestisci i piani</a>
    @endcan
</div>
@if ($piani->isEmpty())
    <p class="text-muted">Nessun piano: senza piano l'iscrizione non addebita un abbonamento (restano da pagare gli eventuali servizi scelti) e le lezioni scalano i carnet.</p>
@else
    <ul class="list-unstyled">
        @foreach ($piani as $piano)
            <li class="{{ $piano->attivo ? '' : 'text-muted' }}">
                {{ $piano->etichetta() }}
                @if ($piano->corso_id === null)<span class="badge bg-light text-dark border ms-1">Tutti i corsi</span>@endif
                @unless ($piano->attivo)<span class="badge bg-secondary ms-1">Non attivo</span>@endunless
            </li>
        @endforeach
    </ul>
@endif
@endsection
