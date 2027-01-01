@extends('layouts.app')

@section('title', 'Documenti')

@php $eliminabili = $documenti->getCollection()->filter(fn ($d) => auth()->user()->can('delete', $d)); @endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-file-earmark-text me-2"></i>Documenti</h1>
    <div class="btn-toolbar mb-2 mb-md-0 gap-2">
        <a href="{{ route('documenti-socio.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-person-lines-fill me-1"></i>Documenti Soci
        </a>
        @if (auth()->user()->isSuperAdmin() || auth()->user()->isAdminAssociazione())
        <a href="{{ route('documenti.cestino') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-trash3 me-1"></i>Cestino
        </a>
        @endif
        @can('create', \App\Models\Documento::class)
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">
            <i class="bi bi-upload me-1"></i>Carica Documento
        </button>
        @endcan
    </div>
</div>

@if (session('link_temporaneo'))
    <div class="alert alert-info alert-dismissible fade show" role="alert">
        <div class="mb-2">
            <i class="bi bi-link-45deg me-1"></i>
            Link di download temporaneo per <strong>{{ session('link_temporaneo_nome') }}</strong>
            (valido {{ \App\Http\Controllers\DocumentiVerbaliScadenze\DocumentoController::MINUTI_LINK_TEMPORANEO }} minuti):
        </div>
        <div class="input-group input-group-sm">
            <input type="text" class="form-control" id="linkTemporaneoInput" value="{{ session('link_temporaneo') }}" readonly>
            <button class="btn btn-outline-secondary" type="button"
                    data-copia-da="linkTemporaneoInput">
                <i class="bi bi-clipboard me-1"></i>Copia
            </button>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Chiudi"></button>
    </div>
@endif

{{-- Filtri unificati (fix del difetto legacy: ricerca e categoria nella stessa query string) --}}
<form method="GET" action="{{ route('documenti.index') }}" class="row g-2 mb-3">
    <div class="col-md-5">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="text" class="form-control" name="search" value="{{ $search }}"
                   placeholder="Cerca per nome file o descrizione...">
        </div>
    </div>
    <div class="col-md-4">
        <select class="form-select" name="category" data-invio-automatico>
            <option value="all" @selected($category === 'all' || $category === '')>Tutte le categorie</option>
            @foreach ($categorie as $cat)
                <option value="{{ $cat }}" @selected($category === $cat)>{{ $cat }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3">
        <button type="submit" class="btn btn-outline-primary">Filtra</button>
        <a href="{{ route('documenti.index') }}" class="btn btn-outline-secondary">Azzera</a>
    </div>
</form>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>{{ $documenti->total() }} {{ $documenti->total() === 1 ? 'documento trovato' : 'documenti trovati' }}</span>
        @if ($eliminabili->isNotEmpty())
            {{-- Le caselle stanno nelle righe, che hanno già i loro moduli: si collegano con l'attributo form --}}
            <form method="POST" action="{{ route('documenti.cestina') }}" id="cestinaForm" data-conferma="Spostare i documenti scelti nel cestino?">
                @csrf
                <input type="hidden" name="search" value="{{ $search }}">
                <input type="hidden" name="category" value="{{ $category }}">
                <button type="submit" class="btn btn-sm btn-outline-danger" id="cestinaScelti" disabled><i class="bi bi-trash me-1"></i><span>Sposta nel cestino</span></button>
            </form>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    @if ($eliminabili->isNotEmpty())
                        <th style="width: 2rem"><input type="checkbox" class="form-check-input" id="scegliTutti" data-seleziona-tutti=".scegli-documento" aria-label="Seleziona tutti i documenti della pagina"></th>
                    @endif
                    <th>Nome File</th>
                    <th>Categoria</th>
                    <th>Caricato da</th>
                    <th>Data</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($documenti as $documento)
                    <tr>
                        @if ($eliminabili->isNotEmpty())
                            <td>
                                @if ($eliminabili->contains($documento))
                                    <input type="checkbox" class="form-check-input scegli-documento" name="documenti[]" value="{{ $documento->id }}" form="cestinaForm" autocomplete="off"
                                           @if ($documento->pubblico) data-visto-da="tutti" @elseif ($documento->visibile_ai_soci) data-visto-da="soci" @endif aria-label="Seleziona {{ $documento->nome_file }}">
                                @endif
                            </td>
                        @endif
                        <td>
                            <strong>{{ $documento->nome_file }}</strong>
                            @if ($documento->pubblico)
                                <span class="badge bg-success-subtle text-success-emphasis border ms-1">
                                    <i class="bi bi-globe2 me-1"></i>Pubblico · {{ ucfirst($documento->categoria_pubblica ?? 'altro') }}
                                </span>
                            @elseif ($documento->visibile_ai_soci)
                                <span class="badge bg-info-subtle text-info-emphasis border ms-1">
                                    <i class="bi bi-people me-1"></i>Per i soci
                                </span>
                            @endif
                            @if ($documento->descrizione)
                                <br><small class="text-muted">{{ $documento->descrizione }}</small>
                            @endif
                        </td>
                        <td>{{ $documento->categoria ?: 'N/D' }}</td>
                        <td>{{ $documento->caricatoDa?->nome_completo ?? 'N/D' }}</td>
                        <td>{{ \App\Support\OraItaliana::di($documento->created_at)?->format('d/m/Y H:i') }}</td>
                        <td class="text-end">
                            <a href="{{ route('documenti.download', $documento) }}" class="btn btn-sm btn-outline-primary" title="Scarica">
                                <i class="bi bi-download"></i>
                            </a>
                            @unless ($documento->visibile_ai_soci)
                            <form method="POST" action="{{ route('documenti.link-temporaneo', $documento) }}" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-outline-info" title="Genera link temporaneo">
                                    <i class="bi bi-link-45deg"></i>
                                </button>
                            </form>
                            @endunless
                            @can('update', $documento)
                                @unless ($documento->pubblico)
                                    @include('documenti-verbali-scadenze._visibilita-soci', ['azione' => route('documenti.visibilita', $documento), 'visibile' => $documento->visibile_ai_soci, 'conferma' => 'Mostrare questo documento a tutti i soci nella loro area?'])
                                @endunless
                                @if ($documento->pubblico)
                                    <form method="POST" action="{{ route('documenti.trasparenza', $documento) }}" class="d-inline"
                                          data-conferma="Rimuovere questo documento dalla pagina Trasparenza pubblica?">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-success" title="Rimuovi dalla Trasparenza">
                                            <i class="bi bi-globe2"></i>
                                        </button>
                                    </form>
                                @else
                                    <button type="button" class="btn btn-sm btn-outline-secondary" title="Pubblica in Trasparenza"
                                            data-bs-toggle="modal" data-bs-target="#trasparenzaModal-{{ $documento->id }}">
                                        <i class="bi bi-globe2"></i>
                                    </button>
                                @endif
                            @endcan
                            @can('delete', $documento)
                            <form method="POST" action="{{ route('documenti.destroy', $documento) }}" class="d-inline"
                                  data-conferma="Sei sicuro di voler eliminare questo documento?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">
                            <i class="bi bi-inbox fs-3 d-block mb-2"></i>Nessun documento trovato.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($documenti->hasPages())
        <div class="card-footer">
            {{ $documenti->links('pagination::bootstrap-5') }}
        </div>
    @endif
</div>

{{-- Modal Trasparenza per riga (addendum): scelta della categoria pubblica --}}
@foreach ($documenti as $documento)
    @can('update', $documento)
        @unless ($documento->pubblico)
            <div class="modal fade" id="trasparenzaModal-{{ $documento->id }}" tabindex="-1"
                 aria-labelledby="trasparenzaModalLabel-{{ $documento->id }}" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form method="POST" action="{{ route('documenti.trasparenza', $documento) }}">
                            @csrf
                            <div class="modal-header">
                                <h5 class="modal-title" id="trasparenzaModalLabel-{{ $documento->id }}">
                                    <i class="bi bi-globe2 me-1"></i>Pubblica in Trasparenza
                                </h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                            </div>
                            <div class="modal-body">
                                <p class="small text-muted mb-3">
                                    <strong>{{ $documento->nome_file }}</strong> sarà scaricabile da chiunque
                                    sulla pagina Trasparenza del mini-sito pubblico.
                                </p>
                                <label class="form-label" for="categoria_pubblica-{{ $documento->id }}">Categoria *</label>
                                <select class="form-select" id="categoria_pubblica-{{ $documento->id }}"
                                        name="categoria_pubblica" required>
                                    @foreach (\App\Models\Documento::CATEGORIE_PUBBLICHE as $categoriaPubblica)
                                        <option value="{{ $categoriaPubblica }}">{{ ucfirst($categoriaPubblica) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                                <button type="submit" class="btn btn-primary">
                                    <i class="bi bi-globe2 me-1"></i>Pubblica
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endunless
    @endcan
@endforeach

@can('create', \App\Models\Documento::class)
{{-- Modal upload --}}
<div class="modal fade" id="uploadModal" tabindex="-1" aria-labelledby="uploadModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('documenti.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="uploadModalLabel">Carica Documento</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="document_file" class="form-label">File <span class="text-danger">*</span></label>
                        <input type="file" class="form-control @error('document_file') is-invalid @enderror"
                               id="document_file" name="document_file" required
                               accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png">
                        @include('partials.scatta-foto', ['per' => 'document_file'])
                        <div class="form-text">Max 10MB. Formati: pdf, doc, docx, xls, xlsx, ppt, pptx, jpg, jpeg, png.</div>
                        <div id="filePreview" class="small mt-1"></div>
                        @error('document_file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="categoria" class="form-label">Categoria</label>
                        <input type="text" class="form-control @error('categoria') is-invalid @enderror"
                               id="categoria" name="categoria" value="{{ old('categoria') }}"
                               placeholder="es. Statuti, Verbali, Regolamenti" list="categorieList">
                        <datalist id="categorieList">
                            @foreach ($categorie as $cat)
                                <option value="{{ $cat }}"></option>
                            @endforeach
                        </datalist>
                        @error('categoria')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="descrizione" class="form-label">Descrizione</label>
                        <textarea class="form-control @error('descrizione') is-invalid @enderror"
                                  id="descrizione" name="descrizione" rows="3">{{ old('descrizione') }}</textarea>
                        @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-upload me-1"></i>Carica</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endcan
@endsection

@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        // Preview del nome file selezionato (comportamento legacy)
        const input = document.getElementById('document_file');
        const preview = document.getElementById('filePreview');
        if (input && preview) {
            input.addEventListener('change', function () {
                preview.innerHTML = this.files.length
                    ? '<i class="bi bi-file-earmark me-1"></i>' + this.files[0].name
                    : '';
            });
        }

        // Quanti documenti sono scelti, e la conferma dice se qualcuno li vede già
        const cestina = document.getElementById('cestinaForm');
        if (cestina) {
            const caselle = Array.from(document.querySelectorAll('.scegli-documento'));
            const tutti = document.getElementById('scegliTutti');
            const pulsante = document.getElementById('cestinaScelti');
            const aggiorna = function () {
                const scelti = caselle.filter((c) => c.checked);
                const conta = (chi) => scelti.filter((c) => c.dataset.vistoDa === chi).length;
                tutti.checked = scelti.length === caselle.length;
                tutti.indeterminate = scelti.length > 0 && scelti.length < caselle.length;
                pulsante.disabled = scelti.length === 0;
                pulsante.querySelector('span').textContent = 'Sposta nel cestino' + (scelti.length ? ' (' + scelti.length + ')' : '');
                const avvisi = [
                    conta('tutti') ? 'Pubblicati sul sito: ' + conta('tutti') + '. Spariscono anche dalla pagina Trasparenza.' : '',
                    conta('soci') ? 'Visibili ai soci: ' + conta('soci') + '. Spariscono anche dalla loro area.' : '',
                ].filter(Boolean);
                cestina.dataset.conferma = (scelti.length === 1 ? 'Spostare un documento nel cestino?' : 'Spostare ' + scelti.length + ' documenti nel cestino?')
                    + (avvisi.length ? '\n\n' + avvisi.join('\n') + ' Se li ripristini tornano visibili.' : '');
            };
            caselle.concat(tutti).forEach((c) => c.addEventListener('change', aggiorna));
            aggiorna();
        }

        // Riapri il modal se l'upload ha errori di validazione
        @if ($errors->hasAny(['document_file', 'categoria', 'descrizione']))
            const carica = document.getElementById('uploadModal');
            if (carica) new bootstrap.Modal(carica).show();
        @endif
    });
</script>
@endpush
