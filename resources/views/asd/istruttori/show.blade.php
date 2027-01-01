@extends('layouts.app')

@section('title', $istruttore->nome_completo.' - '.session('app_name', config('app.name')))

@section('content')
@php
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $numero = fn ($valore) => number_format((float) $valore, 2, ',', '.');
    $puoModificare = auth()->user()?->can('update', $istruttore) ?? false;
    $puoRegistrareOre = auth()->user()?->can('create', \App\Models\OraIstruttore::class) ?? false;
    $puoEliminareOre = auth()->user()?->can('delete', new \App\Models\OraIstruttore(['associazione_id' => $istruttore->associazione_id])) ?? false;
    $puoLiquidare = auth()->user()?->can('create', \App\Models\CompensoIstruttore::class) ?? false;
    // Modulo respinto: la riga in modifica (_riga) o il modulo "Aggiungi ore"
    $rigaInErrore = old('_riga');
    $erroriOre = $rigaInErrore === null && $errors->hasAny(['data', 'ore', 'corso_id', 'importo', 'note']);
    $puoModificareOre = auth()->user()?->can('update', new \App\Models\OraIstruttore(['associazione_id' => $istruttore->associazione_id])) ?? false;
    $serviziOre = app(\App\Services\Asd\OreIstruttoriService::class);
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-start pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <div class="small text-muted"><a href="{{ route('istruttori.index') }}">{{ \App\Support\ParolaDocente::in('Istruttori') }}</a></div>
        <h1 class="h2 mb-1">{{ $istruttore->cognome }} {{ $istruttore->nome }}</h1>
        <div class="text-muted">
            {{ $istruttore->qualifica ?? \App\Support\ParolaDocente::in('Istruttore') }}
            <span class="badge {{ $istruttore->attivo ? 'bg-success' : 'bg-secondary' }} ms-1">{{ $istruttore->attivo ? 'Attivo' : 'Non attivo' }}</span>
        </div>
    </div>
    <div class="d-flex gap-2">
        @can('viewAny', \App\Models\Abilitazione::class)
            <a href="{{ route('abilitazioni.istruttore', $istruttore) }}" class="btn btn-outline-secondary"><i class="bi bi-patch-check me-1"></i>Abilitazioni</a>
        @endcan
        @if ($puoModificare)
            <a href="{{ route('istruttori.edit', $istruttore) }}" class="btn btn-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
        @endif
        @can('delete', $istruttore)
            <form method="POST" action="{{ route('istruttori.destroy', $istruttore) }}" data-conferma="{{ \App\Support\ParolaDocente::in('Eliminare l\'istruttore') }} {{ $istruttore->nome_completo }}? Ore e compensi già liquidati restano.">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
            </form>
        @endcan
    </div>
</div>

<dl class="row mb-4">
    <dt class="col-sm-3">Compenso</dt>
    <dd class="col-sm-9">{{ $istruttore->etichettaCompenso() }} · {{ $istruttore->descrizioneTariffa() }}</dd>
    <dt class="col-sm-3">Rapporto</dt>
    <dd class="col-sm-9">{{ $istruttore->etichettaRapporto() }}</dd>
    <dt class="col-sm-3">Codice fiscale</dt>
    <dd class="col-sm-9">{{ $istruttore->codice_fiscale ?? '—' }}</dd>
    <dt class="col-sm-3">Contatti</dt>
    <dd class="col-sm-9">{{ collect([$istruttore->email, $istruttore->telefono])->filter()->implode(' · ') ?: '—' }}</dd>
    @if ($istruttore->socio)
        <dt class="col-sm-3">Socio</dt>
        <dd class="col-sm-9">
            @can('view', $istruttore->socio)
                <a href="{{ route('soci.show', $istruttore->socio) }}">{{ $istruttore->socio->cognome }} {{ $istruttore->socio->nome }}</a>
            @else
                {{ $istruttore->socio->cognome }} {{ $istruttore->socio->nome }}
            @endcan
            <span class="text-muted small">n. {{ $istruttore->socio->numero_socio }}</span>
        </dd>
    @endif
    @if ($istruttore->socio && app(\App\Services\Asd\SchedeMinori::class)->attive($istruttore->associazione))
        <dt class="col-sm-3">Schede dei minori</dt>
        <dd class="col-sm-9">
            {{ $istruttore->vede_schede_minori ? 'Può aprirle dall\'area soci, a ridosso delle sue lezioni' : 'Non può aprirle' }}
            @can('autorizzaSchedeMinori', $istruttore)
                <form method="POST" action="{{ route('istruttori.schede-minori', $istruttore) }}" class="d-inline">
                    @csrf @method('PUT')
                    <input type="hidden" name="vede_schede_minori" value="{{ $istruttore->vede_schede_minori ? 0 : 1 }}">
                    <button type="submit" class="btn btn-outline-secondary btn-sm">{{ $istruttore->vede_schede_minori ? 'Togli l\'autorizzazione' : 'Autorizza' }}</button>
                </form>
            @endcan
        </dd>
    @endif
    @if ($istruttore->note)
        <dt class="col-sm-3">Note</dt>
        <dd class="col-sm-9">{{ $istruttore->note }}</dd>
    @endif
</dl>

{{-- Corsi assegnati --}}
<h2 class="h5">Corsi <span class="text-muted fw-normal">({{ $assegnazioni->count() }})</span></h2>
<p class="text-muted small">{{ \App\Support\ParolaDocente::in('Tariffa e percentuale vuote = quelle dell\'istruttore. Le modifiche valgono per le ore registrate da ora in poi.') }}</p>
@if ($assegnazioni->isNotEmpty())
    <div class="table-responsive mb-3">
        <table class="table table-sm align-middle">
            <thead><tr><th>Corso</th><th>Tariffa del corso (€)</th><th>Percentuale del corso (%)</th><th class="text-end">Azioni</th></tr></thead>
            <tbody>
                @foreach ($assegnazioni as $assegnazione)
                    <tr>
                        <td>
                            @if ($assegnazione->corso && ! $assegnazione->corso->trashed())
                                <a href="{{ route('corsi.show', $assegnazione->corso) }}">{{ $assegnazione->corso->nome }}</a>
                                @isset($mancano[$assegnazione->corso_id])<span class="badge bg-warning text-dark">Manca: {{ implode(', ', $mancano[$assegnazione->corso_id]) }}</span>@endisset
                            @else
                                {{ $assegnazione->corso->nome ?? '—' }} <span class="badge bg-secondary">Eliminato</span>
                            @endif
                        </td>
                        @if ($puoModificare)
                            <td colspan="2">
                                <form method="POST" action="{{ route('istruttori.corsi.update', [$istruttore, $assegnazione]) }}" class="d-flex gap-1" id="assegnazione-{{ $assegnazione->id }}">
                                    @csrf
                                    @method('PUT')
                                    <label class="visually-hidden" for="tariffa-{{ $assegnazione->id }}">Tariffa del corso</label>
                                    <input type="number" class="form-control form-control-sm" id="tariffa-{{ $assegnazione->id }}" name="tariffa_oraria" min="0" step="0.01" value="{{ $assegnazione->tariffa_oraria }}" placeholder="{{ $istruttore->tariffa_oraria ?? '—' }}" style="max-width: 9rem">
                                    <label class="visually-hidden" for="percentuale-{{ $assegnazione->id }}">Percentuale del corso</label>
                                    <input type="number" class="form-control form-control-sm" id="percentuale-{{ $assegnazione->id }}" name="percentuale" min="0" max="100" step="0.01" value="{{ $assegnazione->percentuale }}" placeholder="{{ $istruttore->percentuale ?? '—' }}" style="max-width: 9rem">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Salva</button>
                                </form>
                            </td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('istruttori.corsi.destroy', [$istruttore, $assegnazione]) }}" class="d-inline" data-conferma="{{ \App\Support\ParolaDocente::in('Togliere il corso all\'istruttore') }}? Le ore registrate restano.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Togli il corso" aria-label="Togli il corso"><i class="bi bi-x-lg"></i></button>
                                </form>
                            </td>
                        @else
                            <td>{{ $assegnazione->tariffa_oraria !== null ? $numero($assegnazione->tariffa_oraria) : '—' }}</td>
                            <td>{{ $assegnazione->percentuale !== null ? $numero($assegnazione->percentuale) : '—' }}</td>
                            <td></td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@else
    <p class="text-muted">Nessun corso assegnato.</p>
@endif
@if ($puoModificare && $corsiDisponibili->isNotEmpty())
    <form method="POST" action="{{ route('istruttori.corsi.store', $istruttore) }}" class="row g-2 align-items-end border rounded p-3 mb-4">
        @csrf
        <div class="col-md-5">
            <label class="form-label" for="assegna-corso">Assegna un corso</label>
            <select class="form-select @error('corso_id') is-invalid @enderror" id="assegna-corso" name="corso_id" required>
                <option value="">Scegli…</option>
                @foreach ($corsiDisponibili as $corso)
                    <option value="{{ $corso->id }}" @selected(old('corso_id') === $corso->id)>{{ $corso->nome }}</option>
                @endforeach
            </select>
            @error('corso_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-3">
            <label class="form-label" for="assegna-tariffa">Tariffa del corso (€)</label>
            <input type="number" class="form-control @error('tariffa_oraria') is-invalid @enderror" id="assegna-tariffa" name="tariffa_oraria" min="0" step="0.01">
            @error('tariffa_oraria')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-2">
            <label class="form-label" for="assegna-percentuale">Percentuale (%)</label>
            <input type="number" class="form-control @error('percentuale') is-invalid @enderror" id="assegna-percentuale" name="percentuale" min="0" max="100" step="0.01">
            @error('percentuale')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-outline-primary w-100">Assegna</button>
        </div>
    </form>
@endif

{{-- Lezioni svolte da registrare --}}
@if ($puoRegistrareOre && $lezioniDaRegistrare->isNotEmpty())
    <h2 class="h5 mt-4">Lezioni svolte da registrare <span class="text-muted fw-normal">({{ $lezioniDaRegistrare->count() }})</span></h2>
    <p class="text-muted small">{{ \App\Support\ParolaDocente::in('Lezioni dei suoi corsi già finite e non ancora registrate come ore: quelle con questo istruttore e quelle senza istruttore indicato.') }}</p>
    <form method="POST" action="{{ route('istruttori.ore.lezioni', $istruttore) }}" class="mb-4">
        @csrf
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th class="w-auto"><span class="visually-hidden">Registra</span></th><th>Data</th><th>Corso</th><th>Orario</th><th class="text-end">Ore</th></tr></thead>
                <tbody>
                    @foreach ($lezioniDaRegistrare as $lezione)
                        <tr>
                            <td><input class="form-check-input" type="checkbox" name="lezioni[]" value="{{ $lezione->id }}" id="lezione-{{ $lezione->id }}" checked aria-label="Registra la lezione del {{ $lezione->data_evento->format('d/m/Y') }}"></td>
                            <td class="text-nowrap"><label for="lezione-{{ $lezione->id }}">{{ $lezione->data_evento->translatedFormat('D d/m/Y') }}</label></td>
                            <td>{{ $lezione->corso->nome ?? $lezione->titolo }}</td>
                            <td class="text-nowrap">{{ $lezione->data_evento->format('H:i') }}{{ $lezione->data_fine ? '–'.$lezione->data_fine->format('H:i') : '' }}</td>
                            <td class="text-end">{{ $numero(app(\App\Services\Asd\OreIstruttoriService::class)->durataOre($lezione)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @error('lezioni')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
        <button type="submit" class="btn btn-sm btn-primary">Registra le lezioni selezionate</button>
    </form>
@endif

{{-- Ore proposte dall'area soci --}}
@if ($puoRegistrareOre && $proposte->isNotEmpty())
    <h2 class="h5 mt-4">Ore proposte da valutare <span class="text-muted fw-normal">({{ $proposte->count() }})</span></h2>
    @error('proposta')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
    @error('motivo')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
    <ul class="list-group mb-4">
        @foreach ($proposte as $proposta)
            <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>{{ $proposta->data->format('d/m/Y') }} · {{ $numero($proposta->ore) }} h · {{ $proposta->corso->nome ?? 'Senza corso' }}<span class="d-block small text-muted">{{ $proposta->note }}</span></span>
                <form method="POST" action="{{ route('istruttori.proposte.valuta', [$istruttore, $proposta]) }}" class="d-flex flex-wrap gap-1">
                    @csrf
                    <label class="visually-hidden" for="motivo-{{ $proposta->id }}">Motivo del rifiuto</label>
                    <input type="text" class="form-control form-control-sm" id="motivo-{{ $proposta->id }}" name="motivo" maxlength="500" placeholder="Motivo, se rifiuti" style="max-width: 14rem">
                    <button type="submit" name="esito" value="approva" class="btn btn-sm btn-primary">Approva</button>
                    <button type="submit" name="esito" value="rifiuta" class="btn btn-sm btn-outline-danger">Rifiuta</button>
                </form>
            </li>
        @endforeach
    </ul>
@endif

{{-- Ore --}}
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 mt-4">
    <h2 class="h5 mb-0">Ore <span class="text-muted fw-normal">({{ $numero($oreDaLiquidare) }} da liquidare)</span></h2>
    @if ($puoRegistrareOre)
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#ore-manuali" aria-expanded="{{ $erroriOre ? 'true' : 'false' }}" aria-controls="ore-manuali">
            <i class="bi bi-plus-lg me-1"></i>Aggiungi ore
        </button>
    @endif
</div>
@if ($puoRegistrareOre)
    <div class="collapse {{ $erroriOre ? 'show' : '' }} mb-3" id="ore-manuali">
        <form method="POST" action="{{ route('istruttori.ore.store', $istruttore) }}" class="row g-2 border rounded p-3">
            @csrf
            <div class="col-md-3">
                <label class="form-label" for="ore-data">Data</label>
                <input type="date" class="form-control @error('data') is-invalid @enderror" id="ore-data" name="data" required value="{{ old('data', \App\Support\OraItaliana::oggi()->toDateString()) }}">
                @error('data')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-2">
                <label class="form-label" for="ore-ore">Ore</label>
                <input type="number" class="form-control @error('ore') is-invalid @enderror" id="ore-ore" name="ore" min="0.25" max="24" step="0.25" required value="{{ old('ore') }}">
                @error('ore')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ore-corso">Corso</label>
                <select class="form-select @error('corso_id') is-invalid @enderror" id="ore-corso" name="corso_id">
                    <option value="">Nessuno</option>
                    @foreach ($assegnazioni as $assegnazione)
                        @if ($assegnazione->corso)
                            <option value="{{ $assegnazione->corso_id }}" @selected(old('corso_id') === $assegnazione->corso_id)>{{ $assegnazione->corso->nome }}</option>
                        @endif
                    @endforeach
                </select>
                @error('corso_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ore-importo">Importo (€)</label>
                <input type="number" class="form-control @error('importo') is-invalid @enderror" id="ore-importo" name="importo" min="0" step="0.01" value="{{ old('importo') }}" placeholder="dalla tariffa">
                @error('importo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <label class="form-label" for="ore-note">Note</label>
                <input type="text" class="form-control @error('note') is-invalid @enderror" id="ore-note" name="note" maxlength="1000" value="{{ old('note') }}">
                @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary btn-sm">Registra</button>
            </div>
        </form>
    </div>
@endif
@if ($ore->isEmpty())
    <p class="text-muted">Nessuna ora registrata.</p>
@else
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle">
            <thead><tr><th>Data</th><th>Corso</th><th>Origine</th><th class="text-end">Ore</th><th class="text-end">Importo</th><th>Stato</th><th class="text-end"></th></tr></thead>
            <tbody>
                @foreach ($ore as $riga)
                    <tr>
                        <td class="text-nowrap">{{ $riga->data->format('d/m/Y') }}</td>
                        <td>{{ $riga->corso->nome ?? '—' }}@if ($riga->note)<div class="small text-muted">{{ $riga->note }}</div>@endif</td>
                        <td>{{ \App\Models\OraIstruttore::ORIGINI[$riga->origine] ?? $riga->origine }}</td>
                        <td class="text-end">{{ $numero($riga->ore) }}</td>
                        <td class="text-end text-nowrap">{{ $euro($riga->importo) }}</td>
                        <td>
                            @if ($riga->compenso)
                                <a href="{{ route('compensi-istruttori.show', $riga->compenso) }}" class="badge bg-success text-decoration-none">Liquidata</a>
                            @else
                                <span class="badge bg-warning">Da liquidare</span>
                            @endif
                        </td>
                        <td class="text-end text-nowrap">
                            @if (! $riga->isLiquidata() && $puoModificareOre)
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#modifica-ore-{{ $riga->id }}"
                                        aria-expanded="{{ $rigaInErrore === $riga->id ? 'true' : 'false' }}" aria-controls="modifica-ore-{{ $riga->id }}" title="Modifica" aria-label="Modifica le ore del {{ $riga->data->format('d/m/Y') }}">
                                    <i class="bi bi-pencil"></i>
                                </button>
                            @endif
                            @if (! $riga->isLiquidata() && $puoEliminareOre)
                                <form method="POST" action="{{ route('istruttori.ore.destroy', [$istruttore, $riga]) }}" class="d-inline" data-conferma="Eliminare le ore del {{ $riga->data->format('d/m/Y') }}?">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina le ore"><i class="bi bi-trash"></i></button>
                                </form>
                            @endif
                        </td>
                    </tr>
                    @if (! $riga->isLiquidata() && $puoModificareOre)
                        @php
                            $inErrore = $rigaInErrore === $riga->id;
                            $valore = fn (string $campo, mixed $attuale) => $inErrore ? old($campo, $attuale) : $attuale;
                            $daLezione = $riga->origine === \App\Models\OraIstruttore::ORIGINE_LEZIONE && $riga->evento_id !== null;
                            $importoAttuale = $serviziOre->importoCalcolato($riga, $istruttore) ? null : (float) $riga->importo;
                            $tariffaRiga = $riga->tariffa_applicata !== null ? $euro($riga->tariffa_applicata) : 'nessuna';
                        @endphp
                        <tr class="collapse {{ $inErrore ? 'show' : '' }}" id="modifica-ore-{{ $riga->id }}" data-modifica-ore="{{ $riga->id }}">
                            <td colspan="7" class="bg-body-tertiary">
                                <form method="POST" action="{{ route('istruttori.ore.update', [$istruttore, $riga]) }}" class="row g-2 align-items-end">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="_riga" value="{{ $riga->id }}">
                                    @if ($daLezione)
                                        <div class="col-md-3">
                                            <span class="form-label d-block small">Data e corso</span>
                                            <span class="small">{{ $riga->data->format('d/m/Y') }} · {{ $riga->corso->nome ?? '—' }} <span class="text-muted">(dalla lezione)</span></span>
                                        </div>
                                    @else
                                        <div class="col-md-2">
                                            <label class="form-label small" for="modifica-data-{{ $riga->id }}">Data</label>
                                            <input type="date" class="form-control form-control-sm @if ($inErrore) @error('data') is-invalid @enderror @endif" id="modifica-data-{{ $riga->id }}" name="data" required
                                                   value="{{ $valore('data', $riga->data->toDateString()) }}">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label small" for="modifica-corso-{{ $riga->id }}">Corso</label>
                                            @php $corsoScelto = $valore('corso_id', $riga->corso_id); @endphp
                                            <select class="form-select form-select-sm @if ($inErrore) @error('corso_id') is-invalid @enderror @endif" id="modifica-corso-{{ $riga->id }}" name="corso_id">
                                                <option value="">Nessuno</option>
                                                @if ($riga->corso && ! $assegnazioni->contains('corso_id', $riga->corso_id))
                                                    <option value="{{ $riga->corso_id }}" @selected($corsoScelto === $riga->corso_id)>{{ $riga->corso->nome }}</option>
                                                @endif
                                                @foreach ($assegnazioni as $assegnazione)
                                                    @if ($assegnazione->corso)
                                                        <option value="{{ $assegnazione->corso_id }}" @selected($corsoScelto === $assegnazione->corso_id)>{{ $assegnazione->corso->nome }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif
                                    <div class="col-md-2">
                                        <label class="form-label small" for="modifica-ore-ore-{{ $riga->id }}">Ore</label>
                                        <input type="number" class="form-control form-control-sm @if ($inErrore) @error('ore') is-invalid @enderror @endif" id="modifica-ore-ore-{{ $riga->id }}" name="ore" min="{{ $riga->origine === \App\Models\OraIstruttore::ORIGINE_LEZIONE ? \App\Http\Requests\Asd\ModificaOraIstruttoreRequest::MINIMO_ORE_LEZIONE : '0.25' }}" max="24" step="0.01" required
                                               value="{{ $valore('ore', (float) $riga->ore) }}">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small" for="modifica-importo-{{ $riga->id }}">Importo (€)</label>
                                        <input type="number" class="form-control form-control-sm @if ($inErrore) @error('importo') is-invalid @enderror @endif" id="modifica-importo-{{ $riga->id }}" name="importo" min="0" step="0.01"
                                               value="{{ $valore('importo', $importoAttuale) }}" placeholder="dalla tariffa">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small" for="modifica-note-{{ $riga->id }}">Note</label>
                                        <input type="text" class="form-control form-control-sm" id="modifica-note-{{ $riga->id }}" name="note" maxlength="1000" value="{{ $valore('note', $riga->note) }}">
                                    </div>
                                    <div class="col-12 d-flex flex-wrap align-items-center gap-2">
                                        <button type="submit" class="btn btn-primary btn-sm">Salva</button>
                                        <span class="form-text m-0">Tariffa applicata: {{ $tariffaRiga }}, resta quella della registrazione. Importo vuoto = calcolato dalla tariffa.</span>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($ore->hasPages())
        <div class="mb-4" data-paginazione-ore>{{ $ore->links() }}</div>
    @endif
@endif

{{-- Compensi --}}
<h2 class="h5 mt-4">Compensi</h2>
@if ($puoLiquidare)
    <form method="GET" action="{{ route('istruttori.show', $istruttore) }}" class="row g-2 align-items-end mb-3">
        <div class="col-auto">
            <label class="form-label" for="calcolo-dal">Dal</label>
            <input type="date" class="form-control" id="calcolo-dal" name="dal" required value="{{ $dal->toDateString() }}">
        </div>
        <div class="col-auto">
            <label class="form-label" for="calcolo-al">Al</label>
            <input type="date" class="form-control" id="calcolo-al" name="al" required value="{{ $al->toDateString() }}">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-primary">Calcola il compenso</button>
        </div>
    </form>
    @if ($anteprima !== null)
        <div class="border rounded p-3 mb-3">
            <h3 class="h6">Compenso dal {{ $dal->format('d/m/Y') }} al {{ $al->format('d/m/Y') }}</h3>
            <dl class="row mb-2">
                <dt class="col-sm-4">Ore da liquidare fino al {{ $al->format('d/m/Y') }}</dt>
                <dd class="col-sm-8">{{ $numero($anteprima['ore_totali']) }} ore ({{ $anteprima['ore']->count() }} righe) · {{ $euro($anteprima['importo_ore']) }}</dd>
                @foreach ($anteprima['percentuali'] as $riga)
                    <dt class="col-sm-4">{{ $riga['corso']->nome }}</dt>
                    <dd class="col-sm-8">{{ $numero($riga['percentuale']) }}% di {{ $euro($riga['base']) }} incassati · {{ $euro($riga['importo']) }}</dd>
                @endforeach
                <dt class="col-sm-4">Totale</dt>
                <dd class="col-sm-8 fw-semibold">{{ $euro($anteprima['importo_totale']) }}</dd>
            </dl>
            @if ($anteprima['ore']->isEmpty() && $anteprima['importo_totale'] <= 0)
                <p class="text-muted mb-0">Niente da liquidare nel periodo.</p>
            @else
                <form method="POST" action="{{ route('istruttori.compensi.store', $istruttore) }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="periodo_dal" value="{{ $dal->toDateString() }}">
                    <input type="hidden" name="periodo_al" value="{{ $al->toDateString() }}">
                    <div class="col-md-8">
                        <label class="form-label" for="liquida-note">Note</label>
                        <input type="text" class="form-control" id="liquida-note" name="note" maxlength="1000">
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary w-100">Liquida</button>
                    </div>
                </form>
            @endif
        </div>
    @endif
    @error('periodo_dal')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
    @error('periodo_al')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
@endif
@if ($compensi->isEmpty())
    <p class="text-muted">Nessun compenso liquidato.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Periodo</th><th class="text-end">Ore</th><th class="text-end">Totale</th><th>Pagamento</th></tr></thead>
            <tbody>
                @foreach ($compensi as $compenso)
                    <tr>
                        <td class="text-nowrap"><a href="{{ route('compensi-istruttori.show', $compenso) }}">{{ $compenso->periodo_dal->format('d/m/Y') }} – {{ $compenso->periodo_al->format('d/m/Y') }}</a></td>
                        <td class="text-end">{{ $numero($compenso->ore_totali) }}</td>
                        <td class="text-end text-nowrap">{{ $euro($compenso->importo_totale) }}</td>
                        <td>
                            @if ($compenso->isPagato())
                                <span class="badge bg-success">Pagato il {{ $compenso->data_pagamento->format('d/m/Y') }}</span>
                            @else
                                <span class="badge bg-warning">Da pagare</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
