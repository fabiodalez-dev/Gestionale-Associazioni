@extends('layouts.app')

@section('title', $corso->nome.' - Corsi - '.session('app_name', config('app.name')))

@php
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $puoPiani = auth()->user()->can('gestisciPiani', $corso);
    $puoIscrivere = auth()->user()->can('gestisciIscrizioni', $corso);
    $puoEliminare = auth()->user()->can('delete', $corso);
    $pianoInErrore = old('_piano');
    $pianiAttivi = $piani->where('attivo', true);
    $completo = $corso->posti_massimi !== null && $iscrittiAttivi >= $corso->posti_massimi;
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1">
                <i class="bi bi-trophy me-2"></i>{{ $corso->nome }}
                @unless ($corso->attivo)<span class="badge bg-secondary fs-6 align-middle">Non attivo</span>@endunless
            </h1>
            <p class="text-muted mb-0">{{ $corso->disciplina }} · stagione {{ $corso->stagione }}</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('corsi.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Corsi</a>
            @can('update', $corso)
                <a href="{{ route('corsi.edit', $corso) }}" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
            @endcan
            @if ($puoEliminare)
                <form method="POST" action="{{ route('corsi.destroy', $corso) }}" data-conferma="Eliminare questo corso?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
                </form>
            @endif
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-info-circle me-1"></i>Dati del corso</div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-5">Periodo</dt>
                        <dd class="col-7">dal {{ $corso->data_inizio->format('d/m/Y') }} al {{ $corso->data_fine->format('d/m/Y') }}</dd>
                        <dt class="col-5">Istruttore</dt>
                        <dd class="col-7">
                            @if ($corso->istruttore)
                                @can('view', $corso->istruttore)
                                    <a href="{{ route('istruttori.show', $corso->istruttore) }}">{{ $corso->istruttore->nome_completo }}</a>
                                @else
                                    {{ $corso->istruttore->nome_completo }}
                                @endcan
                            @else
                                —
                            @endif
                        </dd>
                        <dt class="col-5">Lezioni</dt>
                        <dd class="col-7">{{ $serie ?? ($corso->serie_id ? 'Serie collegata (nessun evento in elenco)' : '—') }}</dd>
                        <dt class="col-5">Posti</dt>
                        <dd class="col-7">
                            {{ $iscrittiAttivi }} {{ $iscrittiAttivi === 1 ? 'iscritto' : 'iscritti' }}
                            @if ($corso->posti_massimi !== null)
                                su {{ $corso->posti_massimi }}
                                @if ($completo)<span class="badge bg-warning text-dark ms-1">Completo</span>@endif
                            @else
                                · senza limite
                            @endif
                        </dd>
                        @if ($corso->descrizione)
                            <dt class="col-12">Descrizione</dt>
                            <dd class="col-12 mb-0">{!! nl2br(e($corso->descrizione)) !!}</dd>
                        @endif
                    </dl>
                </div>
            </div>

            <div class="card mb-3" id="piani">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-cash-coin me-1"></i>Piani tariffari</div>
                <ul class="list-group list-group-flush">
                    @forelse ($piani as $piano)
                        <li class="list-group-item small">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <div class="fw-semibold">
                                        {{ $piano->etichetta() }}
                                        @unless ($piano->attivo)<span class="badge bg-secondary ms-1">Non attivo</span>@endunless
                                    </div>
                                    <div>{{ $piano->prezzo() }}</div>
                                    @if ($piano->tipo === \App\Models\PianoCorso::TIPO_RATEIZZATO)
                                        <div class="text-muted">
                                            @foreach ($piano->rate ?? [] as $rata)
                                                {{ $euro($rata['importo']) }} entro il {{ \Illuminate\Support\Carbon::parse($rata['scadenza'])->format('d/m/Y') }}@if (! $loop->last); @endif
                                            @endforeach
                                        </div>
                                    @endif
                                    <div class="text-muted">{{ $piano->iscrizioni_count }} {{ $piano->iscrizioni_count === 1 ? 'iscrizione' : 'iscrizioni' }}</div>
                                </div>
                                <div class="d-flex gap-1">
                                    @if ($puoPiani)
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#piano-{{ $piano->id }}" aria-expanded="{{ $pianoInErrore === $piano->id ? 'true' : 'false' }}" title="Modifica il piano"><i class="bi bi-pencil"></i></button>
                                    @endif
                                    @if ($puoEliminare && $piano->iscrizioni_count === 0)
                                        <form method="POST" action="{{ route('corsi.piani.destroy', [$corso, $piano]) }}" data-conferma="Eliminare questo piano tariffario?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina il piano"><i class="bi bi-trash"></i></button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                            @if ($puoPiani)
                                <div class="collapse {{ $pianoInErrore === $piano->id ? 'show' : '' }} mt-2" id="piano-{{ $piano->id }}">
                                    <form method="POST" action="{{ route('corsi.piani.update', [$corso, $piano]) }}">
                                        @csrf
                                        @method('PUT')
                                        @include('corsi._piano-campi', ['piano' => $piano, 'prefisso' => $piano->id, 'pianoInErrore' => $pianoInErrore])
                                        <div class="form-text">La modifica vale per le prossime iscrizioni: le quote già generate non cambiano.</div>
                                        <button type="submit" class="btn btn-primary btn-sm mt-2"><i class="bi bi-save me-1"></i>Salva il piano</button>
                                    </form>
                                </div>
                            @endif
                        </li>
                    @empty
                        <li class="list-group-item small text-muted">Nessun piano tariffario: aggiungine uno per iscrivere i soci.</li>
                    @endforelse
                </ul>
                @if ($puoPiani)
                    <div class="card-body border-top">
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#piano-nuovo" aria-expanded="{{ $pianoInErrore === 'nuovo' ? 'true' : 'false' }}">
                            <i class="bi bi-plus-lg me-1"></i>Aggiungi piano
                        </button>
                        <div class="collapse {{ $pianoInErrore === 'nuovo' || $piani->isEmpty() ? 'show' : '' }} mt-2" id="piano-nuovo">
                            <form method="POST" action="{{ route('corsi.piani.store', $corso) }}">
                                @csrf
                                @include('corsi._piano-campi', ['piano' => null, 'prefisso' => 'nuovo', 'pianoInErrore' => $pianoInErrore])
                                <button type="submit" class="btn btn-primary btn-sm mt-2"><i class="bi bi-plus-lg me-1"></i>Aggiungi il piano</button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>

        <div class="col-lg-8">
            @if ($puoIscrivere)
                <div class="card mb-3">
                    <div class="card-header bg-white fw-semibold"><i class="bi bi-person-plus me-1"></i>Iscrivi un socio</div>
                    <div class="card-body">
                        @if (! $corso->attivo)
                            <p class="text-muted small mb-0">Il corso non è attivo: riattivalo per iscrivere nuovi soci.</p>
                        @elseif ($pianiAttivi->isEmpty())
                            <p class="text-muted small mb-0">Aggiungi un piano tariffario attivo per iscrivere i soci.</p>
                        @elseif ($completo)
                            <p class="text-muted small mb-0">Posti esauriti: per iscrivere un altro socio aumenta i posti o ritira un iscritto.</p>
                        @else
                            <form method="POST" action="{{ route('corsi.iscrizioni.store', $corso) }}" class="row g-2 align-items-end">
                                @csrf
                                <div class="col-12 col-md-5">
                                    <label class="form-label small mb-1" for="socioSearch">Socio *</label>
                                    <div class="position-relative">
                                        <input type="text" class="form-control form-control-sm @error('socio_id') is-invalid @enderror" id="socioSearch" autocomplete="off"
                                               placeholder="Cerca per nome o cognome" value="{{ old('socio_nome') }}">
                                        <input type="hidden" name="socio_id" id="socioId" value="{{ old('socio_id') }}">
                                        <input type="hidden" name="socio_nome" id="socioNome" value="{{ old('socio_nome') }}">
                                        <div class="list-group position-absolute w-100 shadow" id="socioResults" style="z-index: 1056; display: none;"></div>
                                        @error('socio_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <label class="form-label small mb-1" for="piano_id">Piano *</label>
                                    <select class="form-select form-select-sm @error('piano_id') is-invalid @enderror" id="piano_id" name="piano_id" required>
                                        @foreach ($pianiAttivi as $piano)
                                            <option value="{{ $piano->id }}" @selected(old('piano_id') === $piano->id)>{{ $piano->etichetta() }} · {{ $piano->prezzo() }}</option>
                                        @endforeach
                                    </select>
                                    @error('piano_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12 col-md-3">
                                    <label class="form-label small mb-1" for="data_iscrizione">Dal</label>
                                    <input type="date" class="form-control form-control-sm @error('data_iscrizione') is-invalid @enderror" id="data_iscrizione" name="data_iscrizione"
                                           value="{{ old('data_iscrizione', now()->toDateString()) }}">
                                    @error('data_iscrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12 col-md-9">
                                    <label class="form-label small mb-1" for="note">Note</label>
                                    <input type="text" class="form-control form-control-sm @error('note') is-invalid @enderror" id="note" name="note" maxlength="255" value="{{ old('note') }}">
                                    @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12 col-md-3">
                                    <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-person-check me-1"></i>Iscrivi</button>
                                </div>
                                <div class="col-12 form-text">
                                    L'iscrizione genera le quote da pagare: una per mese o per trimestre dal periodo dell'iscrizione in poi, una per la stagione, oppure una per rata.
                                </div>
                            </form>
                        @endif
                    </div>
                </div>
            @endif

            <div class="card" id="iscritti">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-people me-1"></i>Iscritti</span>
                    @if ($iscrizioni->isNotEmpty())
                        <a href="{{ route('corsi.iscritti.csv', $corso) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-filetype-csv me-1"></i>Esporta CSV</a>
                    @endif
                </div>
                @if ($iscrizioni->isEmpty())
                    <div class="card-body text-muted small">Nessun iscritto.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Socio</th>
                                    <th>Piano</th>
                                    <th>Iscrizione</th>
                                    <th class="text-center">Quote pagate</th>
                                    <th class="text-end">Da pagare</th>
                                    @if ($puoIscrivere)<th></th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($iscrizioni as $iscrizione)
                                    <tr @class(['text-muted' => $iscrizione->isRitirata()])>
                                        <td>
                                            @if ($iscrizione->socio && ! $iscrizione->socio->trashed() && auth()->user()->can('view', $iscrizione->socio))
                                                <a href="{{ route('soci.show', $iscrizione->socio) }}">{{ $iscrizione->socio->nome_completo }}</a>
                                            @else
                                                {{ $iscrizione->socio?->nome_completo ?? 'Socio eliminato' }}
                                            @endif
                                            @if ($iscrizione->isRitirata())
                                                <span class="badge bg-secondary ms-1">Ritirato il {{ $iscrizione->data_ritiro->format('d/m/Y') }}</span>
                                            @endif
                                            @if ($iscrizione->note)
                                                <div class="small text-muted">{{ $iscrizione->note }}</div>
                                            @endif
                                        </td>
                                        <td class="small">{{ $iscrizione->piano->etichetta() }}</td>
                                        <td class="text-nowrap">{{ $iscrizione->data_iscrizione->format('d/m/Y') }}</td>
                                        <td class="text-center">{{ $iscrizione->quote_pagate_count }} / {{ $iscrizione->quote_count }}</td>
                                        <td class="text-end text-nowrap">{{ $euro($iscrizione->da_pagare ?? 0) }}</td>
                                        @if ($puoIscrivere)
                                            <td class="text-end">
                                                @unless ($iscrizione->isRitirata())
                                                    <form method="POST" action="{{ route('corsi.iscrizioni.ritiro', [$corso, $iscrizione]) }}"
                                                          data-conferma="Ritirare il socio dal corso? Le quote non pagate con scadenza da oggi in poi vengono eliminate; quelle pagate restano.">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i>Ritira</button>
                                                    </form>
                                                @endunless
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script @cspNonce>
    (function () {
        // Piani tariffari: importo per i periodi, righe delle rate per il rateizzato
        document.querySelectorAll('[data-piano]').forEach(function (piano) {
            const tipo = piano.querySelector('[data-piano-tipo]');
            const importo = piano.querySelector('[data-piano-importo]');
            const rate = piano.querySelector('[data-piano-rate]');
            const righe = piano.querySelector('[data-piano-righe]');
            const aggiungi = piano.querySelector('[data-piano-aggiungi-rata]');

            tipo.addEventListener('change', function () {
                const rateizzato = tipo.value === 'rateizzato';
                importo.hidden = rateizzato;
                rate.hidden = !rateizzato;
            });

            aggiungi.addEventListener('click', function () {
                const n = righe.children.length;
                if (n >= {{ \App\Models\PianoCorso::MAX_RATE }}) { return; }
                const riga = righe.children[0].cloneNode(true);
                riga.querySelectorAll('input').forEach(function (input) {
                    input.value = '';
                    input.classList.remove('is-invalid');
                    input.name = input.name.replace(/rate\[\d+\]/, 'rate[' + n + ']');
                    if (input.placeholder) { input.placeholder = 'Importo rata ' + (n + 1); }
                    input.setAttribute('aria-label', input.getAttribute('aria-label').replace(/\d+$/, String(n + 1)));
                });
                riga.querySelectorAll('.invalid-feedback').forEach(function (el) { el.remove(); });
                righe.appendChild(riga);
            });
        });

        // Ricerca del socio da iscrivere
        const searchInput = document.getElementById('socioSearch');
        if (!searchInput) { return; }
        const socioId = document.getElementById('socioId');
        const socioNome = document.getElementById('socioNome');
        const results = document.getElementById('socioResults');
        let debounceTimer = null;

        searchInput.addEventListener('input', function () {
            socioId.value = '';
            socioNome.value = '';
            clearTimeout(debounceTimer);
            const q = this.value.trim();
            if (q.length < 1) { results.style.display = 'none'; return; }
            debounceTimer = setTimeout(function () {
                fetch('{{ route('corsi.cerca-soci') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                    .then(r => r.json())
                    .then(items => {
                        results.innerHTML = '';
                        items.forEach(function (item) {
                            const a = document.createElement('button');
                            a.type = 'button';
                            a.className = 'list-group-item list-group-item-action';
                            a.textContent = item.nome_completo;
                            a.addEventListener('click', function () {
                                socioId.value = item.id;
                                socioNome.value = item.nome_completo;
                                searchInput.value = item.nome_completo;
                                results.style.display = 'none';
                            });
                            results.appendChild(a);
                        });
                        results.style.display = items.length ? 'block' : 'none';
                    });
            }, 300);
        });

        document.addEventListener('click', function (e) {
            if (!results.contains(e.target) && e.target !== searchInput) {
                results.style.display = 'none';
            }
        });
    })();
</script>
@endpush
