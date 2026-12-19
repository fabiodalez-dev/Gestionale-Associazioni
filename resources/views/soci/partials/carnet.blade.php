{{-- Tab "Carnet" della scheda socio (issue #102): carnet di ingressi a
     scalare con aggiunta, modifica ed eliminazione finché non hanno
     ingressi registrati, i carnet in esaurimento e gli ultimi ingressi.
     Partial autonomo: carica da sé i dati. Riceve: $socio. --}}
@php
    $carnetSocio = \App\Models\Carnet::query()
        ->where('socio_id', $socio->id)
        ->withCount('ingressi')
        ->orderByRaw('CASE WHEN data_scadenza IS NULL THEN 1 ELSE 0 END')
        ->orderByDesc('data_scadenza')
        ->orderByDesc('created_at')
        ->get();
    $soglieCarnet = $socio->associazione?->carnet();
    $carnetInEsaurimento = \App\Models\Carnet::query()->where('socio_id', $socio->id)->inEsaurimento($soglieCarnet)->get();
    $ultimiIngressi = \App\Models\CarnetIngresso::query()
        ->where('socio_id', $socio->id)
        ->with(['evento' => fn ($q) => $q->withTrashed()])
        ->orderByDesc('usato_at')
        ->limit(10)
        ->get();
    $puoGestireCarnet = auth()->user()?->can('create', \App\Models\Carnet::class) ?? false;
    $serieCarnet = $puoGestireCarnet || $carnetSocio->whereNotNull('serie_id')->isNotEmpty()
        // Serie di eventi ricorrenti del tenant, dalla più recente: serie_id → "Titolo (dal … al …)"
        ? \App\Models\Evento::query()
            ->whereNotNull('serie_id')
            ->selectRaw('serie_id, MIN(titolo) as titolo, MIN(data_evento) as inizio, MAX(data_evento) as fine')
            ->groupBy('serie_id')
            ->orderByDesc('fine')
            ->limit(200)
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $serie): array => [
                (string) $serie->serie_id => $serie->titolo
                    .' (dal '.\Illuminate\Support\Carbon::parse($serie->inizio)->format('d/m/Y')
                    .' al '.\Illuminate\Support\Carbon::parse($serie->fine)->format('d/m/Y').')',
            ])
            ->all()
        : [];
    // Le serie dei carnet del socio restano tra le opzioni anche oltre le
    // 200 più recenti o con gli eventi eliminati: la modifica non deve
    // togliere la restrizione a chi salva solo le note. Solo per la tabella
    // e la modifica: un carnet nuovo si lega a una serie in calendario
    $serieDeiCarnet = $serieCarnet;
    $serieMancanti = $carnetSocio->pluck('serie_id')->filter()->unique()
        ->reject(fn (string $serieId): bool => isset($serieCarnet[$serieId]))
        ->values();
    if ($serieMancanti->isNotEmpty()) {
        $titoliMancanti = \App\Models\Evento::query()->withTrashed()
            ->whereIn('serie_id', $serieMancanti)
            ->selectRaw('serie_id, MIN(titolo) as titolo')
            ->groupBy('serie_id')
            ->toBase()
            ->pluck('titolo', 'serie_id');
        foreach ($serieMancanti as $serieId) {
            $serieDeiCarnet[$serieId] = isset($titoliMancanti[$serieId])
                ? $titoliMancanti[$serieId].' (eventi non più in calendario)'
                : 'non più presente';
        }
    }
    $formCarnet = old('_carnet');
    $erroriCarnet = $errors->hasAny(['ingressi_totali', 'ingressi_usati', 'data_scadenza', 'serie_id', 'note']);
@endphp

@if ($erroriCarnet)
    <div class="alert alert-danger">
        <ul class="mb-0">
            @foreach (['ingressi_totali', 'ingressi_usati', 'data_scadenza', 'serie_id', 'note'] as $campo)
                @foreach ($errors->get($campo) as $messaggio)
                    <li>{{ $messaggio }}</li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif

@if ($carnetInEsaurimento->isNotEmpty())
    <div class="alert alert-warning d-flex gap-2">
        <i class="bi bi-hourglass-split"></i>
        <div>
            @foreach ($carnetInEsaurimento as $c)
                <div>
                    Carnet da {{ $c->ingressi_totali }} ingressi:
                    @if ($c->isEsaurito())
                        <strong>esaurito</strong>.
                    @else
                        {{ $c->ingressiRimasti() === 1 ? 'resta' : 'restano' }} <strong>{{ $c->ingressiRimasti() }}</strong> {{ $c->ingressiRimasti() === 1 ? 'ingresso' : 'ingressi' }}{{ $c->data_scadenza ? ', scade il '.$c->data_scadenza->format('d/m/Y') : '' }}.
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif

<div class="d-flex justify-content-between align-items-center mb-3">
    <h6 class="mb-0"><i class="bi bi-ticket-perforated me-1"></i>Carnet di ingressi</h6>
    @if ($puoGestireCarnet)
        <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#carnet-nuovo"
                aria-expanded="{{ $formCarnet === 'nuovo' ? 'true' : 'false' }}" aria-controls="carnet-nuovo">
            <i class="bi bi-plus-lg me-1"></i>Aggiungi carnet
        </button>
    @endif
</div>

@if ($puoGestireCarnet)
    <div class="collapse {{ $formCarnet === 'nuovo' ? 'show' : '' }} mb-4" id="carnet-nuovo">
        <form method="POST" action="{{ route('soci.carnet.store', $socio) }}" class="card card-body">
            @csrf
            <input type="hidden" name="_carnet" value="nuovo">
            <div class="row g-3">
                <div class="col-6 col-md-2">
                    <label class="form-label" for="carnet_nuovo_totali">Ingressi</label>
                    <input type="number" class="form-control" id="carnet_nuovo_totali" name="ingressi_totali" min="1" max="1000" required
                           value="{{ $formCarnet === 'nuovo' ? old('ingressi_totali') : 10 }}">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label" for="carnet_nuovo_usati">Già usati</label>
                    <input type="number" class="form-control" id="carnet_nuovo_usati" name="ingressi_usati" min="0" max="1000"
                           value="{{ $formCarnet === 'nuovo' ? old('ingressi_usati', 0) : 0 }}">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label" for="carnet_nuovo_scadenza">Scadenza</label>
                    <input type="date" class="form-control" id="carnet_nuovo_scadenza" name="data_scadenza"
                           value="{{ $formCarnet === 'nuovo' ? old('data_scadenza') : '' }}">
                </div>
                <div class="col-12 col-md-5">
                    <label class="form-label" for="carnet_nuovo_serie">Vale per</label>
                    <select class="form-select" id="carnet_nuovo_serie" name="serie_id">
                        <option value="">Tutti gli eventi che richiedono un carnet</option>
                        @foreach ($serieCarnet as $serieId => $etichetta)
                            <option value="{{ $serieId }}" @selected($formCarnet === 'nuovo' && old('serie_id') === $serieId)>Serie: {{ $etichetta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label" for="carnet_nuovo_note">Note</label>
                    <input type="text" class="form-control" id="carnet_nuovo_note" name="note" maxlength="1000"
                           value="{{ $formCarnet === 'nuovo' ? old('note') : '' }}" placeholder="Es. pagato in contanti, corso del martedì">
                </div>
            </div>
            <div class="form-text">"Già usati" serve per un carnet cartaceo portato nel gestionale: dopo, gli ingressi li scala il check-in con la tessera.</div>
            <div class="text-end mt-2">
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva carnet</button>
            </div>
        </form>
    </div>
@endif

@if ($carnetSocio->isEmpty())
    <p class="text-muted">Nessun carnet per questo socio.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle">
            <thead>
                <tr>
                    <th>Ingressi</th>
                    <th>Scadenza</th>
                    <th>Vale per</th>
                    <th>Stato</th>
                    <th>Note</th>
                    @if ($puoGestireCarnet)<th class="text-end">Azioni</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($carnetSocio as $c)
                    <tr>
                        <td>
                            <strong>{{ $c->ingressiRimasti() }}</strong> su {{ $c->ingressi_totali }}
                            <div class="text-muted small">{{ $c->ingressi_usati }} {{ $c->ingressi_usati === 1 ? 'usato' : 'usati' }}</div>
                        </td>
                        <td>{{ $c->data_scadenza?->format('d/m/Y') ?? 'Nessuna' }}</td>
                        <td>
                            @if ($c->serie_id === null)
                                Tutti gli eventi con carnet
                            @else
                                Serie: {{ $serieDeiCarnet[$c->serie_id] }}
                            @endif
                        </td>
                        <td>
                            @if ($c->isScaduto())
                                <span class="badge bg-secondary">Scaduto</span>
                            @elseif ($c->isEsaurito())
                                <span class="badge bg-danger">Esaurito</span>
                            @elseif ($soglieCarnet !== null && ($soglieCarnet->pochiIngressi($c) || $soglieCarnet->scadePresto($c)))
                                <span class="badge bg-warning text-dark">In esaurimento</span>
                            @else
                                <span class="badge bg-success">Valido</span>
                            @endif
                        </td>
                        <td class="small" style="white-space: pre-line">{{ $c->note }}</td>
                        @if ($puoGestireCarnet)
                            <td class="text-end text-nowrap">
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#carnet-modifica-{{ $c->id }}" title="Modifica carnet">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                @if ($c->ingressi_count === 0)
                                    <form method="POST" action="{{ route('soci.carnet.destroy', [$socio, $c]) }}" class="d-inline"
                                          data-conferma="Eliminare questo carnet?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina carnet">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        @endif
                    </tr>
                    @if ($puoGestireCarnet)
                        @php $suQuesto = $formCarnet === 'carnet-'.$c->id; @endphp
                        <tr class="collapse {{ $suQuesto ? 'show' : '' }}" id="carnet-modifica-{{ $c->id }}">
                            <td colspan="6" class="bg-light">
                                <form method="POST" action="{{ route('soci.carnet.update', [$socio, $c]) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="_carnet" value="carnet-{{ $c->id }}">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-6 col-md-2">
                                            <label class="form-label small" for="carnet_{{ $c->id }}_totali">Ingressi totali</label>
                                            <input type="number" class="form-control form-control-sm" id="carnet_{{ $c->id }}_totali" name="ingressi_totali"
                                                   min="{{ max(1, $c->ingressi_usati) }}" max="1000" required
                                                   value="{{ $suQuesto ? old('ingressi_totali') : $c->ingressi_totali }}">
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label small" for="carnet_{{ $c->id }}_scadenza">Scadenza</label>
                                            <input type="date" class="form-control form-control-sm" id="carnet_{{ $c->id }}_scadenza" name="data_scadenza"
                                                   value="{{ $suQuesto ? old('data_scadenza') : $c->data_scadenza?->toDateString() }}">
                                        </div>
                                        <div class="col-12 col-md-4">
                                            <label class="form-label small" for="carnet_{{ $c->id }}_serie">Vale per</label>
                                            @php $serieScelta = $suQuesto ? old('serie_id') : $c->serie_id; @endphp
                                            <select class="form-select form-select-sm" id="carnet_{{ $c->id }}_serie" name="serie_id">
                                                <option value="">Tutti gli eventi che richiedono un carnet</option>
                                                @foreach ($serieDeiCarnet as $serieId => $etichetta)
                                                    <option value="{{ $serieId }}" @selected($serieScelta === $serieId)>Serie: {{ $etichetta }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-3">
                                            <label class="form-label small" for="carnet_{{ $c->id }}_note">Note</label>
                                            <input type="text" class="form-control form-control-sm" id="carnet_{{ $c->id }}_note" name="note" maxlength="1000"
                                                   value="{{ $suQuesto ? old('note') : $c->note }}">
                                        </div>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mt-2">
                                        <span class="form-text m-0">Gli ingressi usati ({{ $c->ingressi_usati }}) li scala il check-in: il totale non può scendere sotto.</span>
                                        <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-check-lg me-1"></i>Salva</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
@endif

@if ($ultimiIngressi->isNotEmpty())
    <h6 class="mt-4"><i class="bi bi-clock-history me-1"></i>Ultimi ingressi scalati</h6>
    <ul class="list-group list-group-flush">
        @foreach ($ultimiIngressi as $ingresso)
            <li class="list-group-item px-0 d-flex justify-content-between">
                <span>{{ $ingresso->evento?->titolo ?? 'Evento eliminato' }}</span>
                <span class="text-muted small">{{ $ingresso->usato_at->format('d/m/Y H:i') }}</span>
            </li>
        @endforeach
    </ul>
@endif
