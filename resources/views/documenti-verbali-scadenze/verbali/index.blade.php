@extends('layouts.app')

@section('title', 'Verbali')

@php
    /** @var \App\Models\Utente $utenteCorrente */
    $utenteCorrente = auth()->user();
    $isAdmin = $utenteCorrente->isSuperAdmin() || $utenteCorrente->isAdminAssociazione();
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-journal-text me-2"></i>Verbali</h1>
    <div class="btn-toolbar mb-2 mb-md-0 gap-2">
        @if ($isAdmin)
        <a href="{{ route('verbali.cestino') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-trash3 me-1"></i>Cestino
        </a>
        @endif
        @if ($organi !== [] && $anni !== [])
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#libroModal">
            <i class="bi bi-book me-1"></i>Libro dei verbali
        </button>
        @endif
        @can('create', \App\Models\Verbale::class)
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#verbaleModal">
            <i class="bi bi-plus-lg me-1"></i>Nuovo Verbale
        </button>
        @endcan
    </div>
</div>

{{-- Filtri unificati (ricerca + tipo nella stessa query string) --}}
<form method="GET" action="{{ route('verbali.index') }}" class="row g-2 mb-3">
    <div class="col-md-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="text" class="form-control" name="search" value="{{ $search }}"
                   placeholder="Cerca nel contenuto (titolo, presenti, OdG, deliberazioni)...">
        </div>
    </div>
    <div class="col-md-3">
        <select class="form-select" name="type" data-invio-automatico>
            <option value="all" @selected($type === 'all' || $type === '')>Tutti i tipi</option>
            @foreach ($tipiRiunione as $tipo)
                <option value="{{ $tipo }}" @selected($type === $tipo)>{{ $tipo }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-2">
        <select class="form-select" name="anno" data-invio-automatico>
            <option value="">Tutti gli anni</option>
            @foreach ($anni as $a)
                <option value="{{ $a }}" @selected($annoFiltro === $a)>{{ $a }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3">
        <button type="submit" class="btn btn-outline-primary">Filtra</button>
        <a href="{{ route('verbali.index') }}" class="btn btn-outline-secondary">Azzera</a>
    </div>
</form>

<div class="card">
    <div class="card-header">{{ $verbali->total() }} {{ $verbali->total() === 1 ? 'verbale trovato' : 'verbali trovati' }}</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>N.</th>
                    <th>Titolo</th>
                    <th>Data Riunione</th>
                    <th>Tipo</th>
                    <th>Stato</th>
                    <th>Firme</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($verbali as $verbale)
                    <tr>
                        <td>
                            @if ($verbale->numero_completo)
                                <strong>{{ $verbale->numero_completo }}</strong>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td>
                            <strong>{{ $verbale->titolo }}</strong>
                            @if ($verbale->evento)
                                <br><small class="text-muted"><i class="bi bi-calendar-event me-1"></i>{{ $verbale->evento->titolo }}</small>
                            @endif
                            @if ($verbale->presenti)
                                <br><small class="text-muted">Partecipanti: {{ \Illuminate\Support\Str::limit($verbale->presenti, 50) }}</small>
                            @endif
                        </td>
                        <td>{{ $verbale->data_riunione->format('d/m/Y') }}</td>
                        <td><span class="badge bg-info text-dark">{{ $verbale->tipo_riunione }}</span></td>
                        <td>
                            @if ($verbale->approvato)
                                <span class="badge bg-success">Approvato</span>
                                <br><small class="text-muted">
                                    da {{ $verbale->approvatoDa?->nome_completo ?? 'N/D' }}
                                    @if ($verbale->data_approvazione) il {{ $verbale->data_approvazione->format('d/m/Y') }} @endif
                                </small>
                            @else
                                <span class="badge bg-warning text-dark">In attesa</span>
                            @endif
                            @if ($verbale->visibile_ai_soci)
                                <span class="badge bg-info-subtle text-info-emphasis border"><i class="bi bi-people me-1"></i>Per i soci</span>
                            @endif
                        </td>
                        <td>
                            @php $firmati = $verbale->firmatari->whereNotNull('firmato_at')->count(); @endphp
                            @if ($verbale->firmatari->isNotEmpty())
                                <span class="badge bg-secondary">{{ $firmati }}/{{ $verbale->firmatari->count() }}</span>
                            @else
                                <span class="text-muted small">—</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal"
                                    data-bs-target="#viewModal{{ $verbale->id }}" title="Visualizza">
                                <i class="bi bi-eye"></i>
                            </button>
                            <a href="{{ route('verbali.pdf', $verbale) }}" class="btn btn-sm btn-outline-primary" title="Esporta PDF">
                                <i class="bi bi-file-pdf"></i>
                            </a>
                            <a href="{{ route('allegati.index', ['verbali', $verbale->id]) }}" class="btn btn-sm btn-outline-secondary" title="Allegati">
                                <i class="bi bi-paperclip"></i><span class="visually-hidden">Allegati</span>
                            </a>
                            @if ($firmati === 0)
                            @can('update', $verbale)
                            <a href="{{ route('verbali.index', array_merge(request()->query(), ['edit' => $verbale->id])) }}"
                               class="btn btn-sm btn-outline-warning" title="Modifica">
                                <i class="bi bi-pencil"></i>
                            </a>
                            @endcan
                            @endif
                            @if (! $verbale->approvato)
                                @can('approve', $verbale)
                                <form method="POST" action="{{ route('verbali.approva', $verbale) }}" class="d-inline"
                                      data-conferma="Approvare questo verbale?">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-success" title="Approva">
                                        <i class="bi bi-check-lg"></i>
                                    </button>
                                </form>
                                @endcan
                            @elseif (in_array($verbale->tipo_riunione, $assemblee, true))
                                @can('update', $verbale)
                                    @include('documenti-verbali-scadenze._visibilita-soci', ['azione' => route('verbali.visibilita', $verbale), 'visibile' => $verbale->visibile_ai_soci, 'conferma' => 'Mostrare questo verbale a tutti i soci? Leggeranno anche i nomi scritti tra i presenti e nel testo. Gli allegati restano riservati.'])
                                @endcan
                            @endif
                            @if ($firmati === 0)
                            @can('delete', $verbale)
                            <form method="POST" action="{{ route('verbali.destroy', $verbale) }}" class="d-inline"
                                  data-conferma="Sei sicuro di voler eliminare questo verbale?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            <i class="bi bi-inbox fs-3 d-block mb-2"></i>Nessun verbale trovato.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($verbali->hasPages())
        <div class="card-footer">
            {{ $verbali->links('pagination::bootstrap-5') }}
        </div>
    @endif
</div>

{{-- Modal visualizzazione (uno per verbale, pattern legacy) --}}
@foreach ($verbali as $verbale)
<div class="modal fade" id="viewModal{{ $verbale->id }}" tabindex="-1" aria-hidden="true" aria-labelledby="viewModal{{ $verbale->id }}-titolo">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="viewModal{{ $verbale->id }}-titolo">
                    @if ($verbale->numero_completo)<span class="badge bg-secondary me-1">{{ $verbale->numero_completo }}</span>@endif
                    {{ $verbale->titolo }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <div class="row mb-2">
                    <div class="col-md-6"><strong>Data Riunione:</strong> {{ $verbale->data_riunione->format('d/m/Y') }}</div>
                    <div class="col-md-6"><strong>Tipo:</strong> {{ $verbale->tipo_riunione }}</div>
                </div>
                @if ($verbale->evento)
                    <div class="mb-2">
                        <strong>Evento collegato:</strong>
                        {{ $verbale->evento->titolo }}
                        @if ($verbale->evento->data_evento)<span class="text-muted small">({{ $verbale->evento->data_evento->format('d/m/Y') }})</span>@endif
                    </div>
                @endif
                @if ($verbale->presenti)
                    <div class="mb-2"><strong>Partecipanti:</strong><br>{!! nl2br(e($verbale->presenti)) !!}</div>
                @endif
                @if ($verbale->ordine_del_giorno)
                    <div class="mb-2"><strong>Ordine del Giorno:</strong><br>{!! nl2br(e($verbale->ordine_del_giorno)) !!}</div>
                @endif
                @if ($verbale->deliberazioni)
                    <div class="mb-2"><strong>Deliberazioni:</strong><br>{!! nl2br(e($verbale->deliberazioni)) !!}</div>
                @endif

                <hr>
                <h6><i class="bi bi-pen me-1"></i>Firmatari</h6>
                @if ($verbale->firmatari->isEmpty())
                    <p class="text-muted small mb-2">Nessun firmatario registrato.</p>
                @else
                    @if ($verbale->firmatari->whereNotNull('firmato_at')->isNotEmpty())
                        <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span><i class="bi bi-lock me-1"></i>Il verbale è firmato: testo e allegati non si cambiano.</span>
                            @can('update', $verbale)
                            <form method="POST" action="{{ route('verbali.riapri', $verbale) }}" data-conferma="Riaprire il verbale? Tutte le firme si annullano e vanno raccolte di nuovo.{{ $verbale->approvato ? ' Si annulla anche l\'approvazione'.($verbale->visibile_ai_soci ? ' e i soci non lo leggono più' : '').'.' : '' }}">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger">Riapri</button>
                            </form>
                            @endcan
                        </div>
                    @endif
                    <ul class="list-group mb-3">
                        @foreach ($verbale->firmatari as $firmatario)
                            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <span>
                                    {{ $firmatario->nominativo }}
                                    @if ($firmatario->ruolo)<span class="badge bg-light text-dark border ms-1">{{ $firmatario->ruolo }}</span>@endif
                                    @if ($firmatario->firmato_at)
                                        <span class="badge bg-success ms-1 text-wrap">{{ $firmatario->descrizioneFirma() }}</span>
                                    @else
                                        <span class="badge bg-warning text-dark ms-1">Da firmare</span>
                                        @if ($firmatario->invitato_il)<span class="small text-muted ms-1">link inviato il {{ $firmatario->invitato_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}</span>@endif
                                    @endif
                                </span>
                                @can('update', $verbale)
                                @if (! $firmatario->firmato_at)
                                <span class="d-flex flex-wrap gap-2">
                                    @if ($firmatario->indirizzo())
                                    <form method="POST" action="{{ route('verbali.firmatari.invita', [$verbale, $firmatario]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-primary">{{ $firmatario->invitato_il ? 'Rimanda il link' : 'Manda il link per firmare' }}</button>
                                    </form>
                                    @endif
                                    <form method="POST" action="{{ route('verbali.firmatari.firma', [$verbale, $firmatario]) }}" data-conferma="Segnare che ha firmato la copia su carta? Da quel momento il testo non si cambia.">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-success">Ha firmato su carta</button>
                                    </form>
                                    <form method="POST" action="{{ route('verbali.firmatari.destroy', [$verbale, $firmatario]) }}"
                                          data-conferma="Rimuovere questo firmatario?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger" title="Rimuovi">
                                            <i class="bi bi-x-lg"></i><span class="visually-hidden">Rimuovi {{ $firmatario->nominativo }}</span>
                                        </button>
                                    </form>
                                </span>
                                @endif
                                @endcan
                            </li>
                        @endforeach
                    </ul>
                @endif

                @can('update', $verbale)
                <form method="POST" action="{{ route('verbali.firmatari.store', $verbale) }}" class="row g-2">
                    @csrf
                    <div class="col-md-4">
                        <select class="form-select form-select-sm" name="socio_id">
                            <option value="">Socio...</option>
                            @foreach ($soci as $socio)
                                <option value="{{ $socio->id }}">{{ $socio->cognome }} {{ $socio->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <input type="text" class="form-control form-control-sm" name="nome" placeholder="o nominativo libero">
                    </div>
                    <div class="col-md-3">
                        <input type="text" class="form-control form-control-sm" name="ruolo" placeholder="Ruolo (es. Presidente)">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-sm btn-outline-primary w-100">Aggiungi</button>
                    </div>
                </form>
                @endcan
            </div>
            <div class="modal-footer">
                <a href="{{ route('verbali.pdf', $verbale) }}" class="btn btn-outline-primary">
                    <i class="bi bi-file-pdf me-1"></i>Esporta PDF
                </a>
                <button type="button" class="btn btn-secondary" data-stampa>
                    <i class="bi bi-printer me-1"></i>Stampa
                </button>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Chiudi</button>
            </div>
        </div>
    </div>
</div>
@endforeach

@if ($organi !== [] && $anni !== [])
<div class="modal fade" id="libroModal" tabindex="-1" aria-labelledby="libroModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('verbali.libro.store') }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="libroModalLabel">Libro dei verbali</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <p>Un PDF con tutti i verbali di un organo per un anno, l'indice e le pagine numerate.</p>
                    <div class="mb-3">
                        <label for="libro-organo" class="form-label">Organo</label>
                        <select class="form-select" id="libro-organo" name="organo">@foreach ($organi as $organo)<option value="{{ $organo }}">{{ $organo }}</option>@endforeach</select>
                    </div>
                    <div class="mb-3">
                        <label for="libro-anno" class="form-label">Anno</label>
                        <select class="form-select" id="libro-anno" name="anno">@foreach ($anni as $a)<option value="{{ $a }}">{{ $a }}</option>@endforeach</select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary">Prepara il PDF</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

{{-- Modal create/edit (pattern legacy: ?edit=<uuid> precompila e auto-apre) --}}
@can('create', \App\Models\Verbale::class)
<div class="modal fade" id="verbaleModal" tabindex="-1" aria-labelledby="verbaleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST"
                  action="{{ $verbaleInModifica ? route('verbali.update', $verbaleInModifica) : route('verbali.store') }}">
                @csrf
                @if ($verbaleInModifica)
                    @method('PUT')
                @endif
                <div class="modal-header">
                    <h5 class="modal-title" id="verbaleModalLabel">
                        {{ $verbaleInModifica ? 'Modifica Verbale' : 'Nuovo Verbale' }}
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    @if ($verbaleInModifica?->approvato)
                        <div class="alert alert-warning small">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Questo verbale è approvato: salvando le modifiche l'approvazione sarà azzerata.
                        </div>
                    @endif
                    <div class="mb-3">
                        <label for="titolo" class="form-label">Titolo <span class="text-danger">*</span></label>
                        <input type="text" class="form-control @error('titolo') is-invalid @enderror" id="titolo" name="titolo"
                               value="{{ old('titolo', $verbaleInModifica?->titolo) }}" required>
                        @error('titolo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="data_riunione" class="form-label">Data Riunione <span class="text-danger">*</span></label>
                            <input type="date" class="form-control @error('data_riunione') is-invalid @enderror"
                                   id="data_riunione" name="data_riunione"
                                   value="{{ old('data_riunione', $verbaleInModifica?->data_riunione?->format('Y-m-d')) }}" required>
                            @error('data_riunione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="tipo_riunione" class="form-label">Tipo Riunione <span class="text-danger">*</span></label>
                            <select class="form-select @error('tipo_riunione') is-invalid @enderror" id="tipo_riunione" name="tipo_riunione" required>
                                @foreach ($tipiRiunione as $tipo)
                                    <option value="{{ $tipo }}" @selected(old('tipo_riunione', $verbaleInModifica?->tipo_riunione) === $tipo)>{{ $tipo }}</option>
                                @endforeach
                            </select>
                            @error('tipo_riunione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="evento_id" class="form-label">Evento collegato <span class="text-muted small">(opzionale, es. assemblea)</span></label>
                        <select class="form-select @error('evento_id') is-invalid @enderror" id="evento_id" name="evento_id">
                            <option value="">Nessun evento</option>
                            @foreach ($eventi as $evento)
                                <option value="{{ $evento->id }}"
                                        @selected(old('evento_id', $verbaleInModifica?->evento_id) === $evento->id)>
                                    {{ $evento->titolo }}@if ($evento->data_evento) — {{ $evento->data_evento->format('d/m/Y') }}@endif
                                </option>
                            @endforeach
                        </select>
                        @error('evento_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="presenti" class="form-label">Presenti</label>
                        <textarea class="form-control @error('presenti') is-invalid @enderror" id="presenti" name="presenti"
                                  rows="2" placeholder="Elenco dei partecipanti...">{{ old('presenti', $verbaleInModifica?->presenti) }}</textarea>
                        @error('presenti')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @include('partials.dettatura')
                    <div class="mb-3">
                        <label for="ordine_del_giorno" class="form-label">Ordine del Giorno</label>
                        <textarea class="form-control @error('ordine_del_giorno') is-invalid @enderror" id="ordine_del_giorno"
                                  name="ordine_del_giorno" rows="3" data-dettatura>{{ old('ordine_del_giorno', $verbaleInModifica?->ordine_del_giorno) }}</textarea>
                        @error('ordine_del_giorno')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="deliberazioni" class="form-label">Deliberazioni</label>
                        <textarea class="form-control @error('deliberazioni') is-invalid @enderror" id="deliberazioni"
                                  name="deliberazioni" rows="3" data-dettatura>{{ old('deliberazioni', $verbaleInModifica?->deliberazioni) }}</textarea>
                        @error('deliberazioni')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        @if ($modelliDelibera !== [])
                            <div class="input-group input-group-sm mt-2">
                                <select class="form-select" id="modelloDelibera" aria-label="Modello di delibera">@foreach ($modelliDelibera as $modello)<option value="{{ $modello['testo'] }}">{{ $modello['nome'] }}</option>@endforeach</select>
                                <button type="button" class="btn btn-outline-secondary" id="inserisciModello">Aggiungi il testo</button>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-save me-1"></i>{{ $verbaleInModifica ? 'Aggiorna' : 'Salva' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endcan
@endsection

@can('create', \App\Models\Verbale::class)
@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        // Edit flow legacy: il modal si auto-apre con il form precompilato
        @if ($verbaleInModifica || $errors->any())
            new bootstrap.Modal(document.getElementById('verbaleModal')).show();
        @endif
        document.getElementById('inserisciModello')?.addEventListener('click', function () {
            const campo = document.getElementById('deliberazioni');
            campo.value = (campo.value.trimEnd() + '\n\n' + document.getElementById('modelloDelibera').value).trim();
            campo.focus();
        });
    });
</script>
@endpush
@endcan
