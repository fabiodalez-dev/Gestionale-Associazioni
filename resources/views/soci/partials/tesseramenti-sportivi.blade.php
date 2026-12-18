{{--
    Tesseramenti sportivi del socio (#100) nel tab Tesseramento: ente (CONI,
    FSN, DSA, EPS), numero di tessera dell'ente, disciplina e stagione.
    Aggiunta, modifica ed eliminazione con soci.update. Richiede $socio con
    la relazione tesseramentiSportivi (caricata da SocioController::show).
--}}
@php
    $tesseramentiSportivi = $socio->tesseramentiSportivi;
    $tipiEnte = \App\Models\TesseramentoSportivo::TIPI_ENTE;
    // Suggerimenti dai tesseramenti già registrati nell'associazione, così
    // lo stesso ente si scrive sempre allo stesso modo (filtri ed export)
    $entiUsati = \App\Models\TesseramentoSportivo::query()->distinct()->orderBy('ente_nome')->pluck('ente_nome');
    $disciplineUsate = \App\Models\TesseramentoSportivo::query()->whereNotNull('disciplina')->distinct()->orderBy('disciplina')->pluck('disciplina');
    // Stagione proposta secondo il mese di inizio configurato per l'associazione
    $meseInizioStagione = $socio->associazione?->tesseramento()->mese_inizio_stagione ?? \App\Settings\TesseramentoSettings::MESE_INIZIO_STAGIONE_DEFAULT;
    $stagioneProposta = \App\Models\TesseramentoSportivo::stagioneCorrente(null, $meseInizioStagione);
    $puoModificare = auth()->user()?->can('update', $socio) ?? false;
@endphp

<div class="card mb-4" id="tesseramenti-sportivi">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <h5 class="mb-0">Tesseramento sportivo</h5>
                <div class="small text-muted">Tipo di adesione: <span class="fw-semibold">{{ $socio->tipoAdesioneLabel() }}</span></div>
            </div>
            @if ($puoModificare)
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#nuovoTesseramentoSportivo" aria-expanded="false" aria-controls="nuovoTesseramentoSportivo">
                    <i class="bi bi-plus-lg me-1"></i>Aggiungi tesseramento
                </button>
            @endif
        </div>

        <datalist id="entiSportiviUsati">
            @foreach ($entiUsati as $enteUsato)
                <option value="{{ $enteUsato }}"></option>
            @endforeach
        </datalist>
        <datalist id="disciplineSportiveUsate">
            @foreach ($disciplineUsate as $disciplinaUsata)
                <option value="{{ $disciplinaUsata }}"></option>
            @endforeach
        </datalist>

        @if ($puoModificare)
            <div class="collapse mb-3 {{ old('_modulo') === 'nuovo' ? 'show' : '' }}" id="nuovoTesseramentoSportivo">
                <form method="POST" action="{{ route('soci.tesseramenti-sportivi.store', $socio) }}" class="row g-2 align-items-end border rounded p-2">
                    @csrf
                    @include('soci.partials.tesseramento-sportivo-campi', ['prefisso' => 'nuovo', 'tesseramento' => null, 'stagioneProposta' => $stagioneProposta])
                    <div class="col-md-1">
                        <button type="submit" class="btn btn-primary w-100" title="Salva"><i class="bi bi-check-lg"></i><span class="visually-hidden">Salva</span></button>
                    </div>
                </form>
            </div>
        @endif

        @if ($tesseramentiSportivi->isEmpty())
            <p class="text-muted mb-0">Nessun tesseramento sportivo registrato.</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Stagione</th>
                            <th>Ente</th>
                            <th>N. tessera ente</th>
                            <th>Disciplina</th>
                            @if ($puoModificare)
                                <th class="text-end">Azioni</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($tesseramentiSportivi as $tesseramento)
                            <tr>
                                <td class="fw-semibold">{{ $tesseramento->stagione ?: '—' }}</td>
                                <td>
                                    {{ $tesseramento->ente_nome }}
                                    <span class="badge text-bg-light border" title="{{ $tipiEnte[$tesseramento->ente_tipo] ?? $tesseramento->ente_tipo }}">{{ $tesseramento->ente_tipo }}</span>
                                </td>
                                <td>{{ filled($tesseramento->numero_tessera) ? $tesseramento->numero_tessera : '—' }}</td>
                                <td>{{ filled($tesseramento->disciplina) ? $tesseramento->disciplina : '—' }}</td>
                                @if ($puoModificare)
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#modificaTesseramento-{{ $tesseramento->id }}" aria-expanded="false" aria-controls="modificaTesseramento-{{ $tesseramento->id }}" title="Modifica">
                                            <i class="bi bi-pencil"></i><span class="visually-hidden">Modifica</span>
                                        </button>
                                        <form method="POST" action="{{ route('soci.tesseramenti-sportivi.destroy', [$socio, $tesseramento]) }}" class="d-inline"
                                              data-conferma="Eliminare questo tesseramento sportivo?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i><span class="visually-hidden">Elimina</span></button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                            @if ($puoModificare)
                                {{-- Riaperto se la modifica è stata rifiutata, con i valori inviati --}}
                                <tr class="collapse {{ old('_modulo') === 'mod-'.$tesseramento->id ? 'show' : '' }}" id="modificaTesseramento-{{ $tesseramento->id }}">
                                    <td colspan="5">
                                        <form method="POST" action="{{ route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]) }}" class="row g-2 align-items-end">
                                            @csrf
                                            @method('PUT')
                                            @include('soci.partials.tesseramento-sportivo-campi', ['prefisso' => 'mod-'.$tesseramento->id, 'tesseramento' => $tesseramento, 'stagioneProposta' => null])
                                            <div class="col-md-1">
                                                <button type="submit" class="btn btn-primary w-100" title="Salva modifiche"><i class="bi bi-check-lg"></i><span class="visually-hidden">Salva modifiche</span></button>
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
    </div>
</div>
