@extends('layouts.app')

@section('title', 'Template Tessere')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-file-text me-2"></i>Template Tessere</h1>
    <div class="btn-toolbar gap-2">
        <a href="{{ route('tessere.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Tessere
        </a>
        @can('create', \App\Models\TesseraTemplate::class)
        <button type="button" class="btn btn-primary" id="btnNuovoTemplate">
            <i class="bi bi-plus-lg me-1"></i>Nuovo Template
        </button>
        @endcan
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <p class="mb-1">Il testo del template viene stampato nel PDF della tessera. Placeholder disponibili:</p>
        <code class="small">{{ '{NOME} {COGNOME} {NOME_COMPLETO} {NUMERO_SOCIO} {CODICE_FISCALE} {INDIRIZZO} {CITTA} {PROVINCIA} {CAP} {TIPO_SOCIO} {CATEGORIA_SOCIO} {NUMERO_TESSERA} {ANNO_VALIDITA} {DATA_EMISSIONE} {DATA_SCADENZA} {ASSOCIAZIONE_NOME} {ASSOCIAZIONE_CODICE_FISCALE} {ASSOCIAZIONE_PARTITA_IVA} {ASSOCIAZIONE_INDIRIZZO} {ASSOCIAZIONE_CITTA} {ASSOCIAZIONE_PROVINCIA} {ASSOCIAZIONE_CAP} {ASSOCIAZIONE_EMAIL} {ASSOCIAZIONE_TELEFONO}' }}</code>
        <p class="small text-muted mt-2 mb-0">Il template specifico per tipo socio ha precedenza su quello generico; in assenza di entrambi si usa il testo tessera della categoria del socio.</p>
    </div>
</div>

@can('create', \App\Models\TesseraTemplate::class)
<div class="card mb-3">
    <div class="card-body">
        <p class="mb-2">La tessera formato carta si può disegnare: grafica dell'associazione, posizione dei dati, foto e QR. Il disegno vale per card CR80, A4 da 10 biglietti, stampa massiva e area soci. Senza un disegno in uso resta la tessera classica.</p>
        <form method="POST" action="{{ route('tessere.disegno.nuovo') }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="disegnoTipoSocio">Per quali soci</label>
                <select class="form-select" id="disegnoTipoSocio" name="tipo_socio_id">
                    <option value="">Generico (tutti i tipi)</option>
                    @foreach ($tipiSocio as $tipo)
                        <option value="{{ $tipo->id }}">{{ $tipo->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary"><i class="bi bi-palette me-1"></i>Disegna la tessera</button>
            </div>
        </form>
    </div>
</div>
@endcan

<div class="card">
    <div class="card-header">Template configurati</div>
    <div class="card-body">
        @if ($templates->isEmpty())
            <p class="text-muted text-center py-4 mb-0">Nessun template configurato. Verrà usato il testo tessera della categoria socio.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Titolo</th>
                            <th>Tipo socio</th>
                            <th>Attivo</th>
                            <th>Anteprima</th>
                            <th>Tessera</th>
                            <th class="text-end">Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($templates as $template)
                            <tr>
                                <td>{{ $template->titolo }}</td>
                                <td>
                                    @if ($template->tipoSocio)
                                        <span class="badge bg-primary">{{ $template->tipoSocio->nome }}</span>
                                    @else
                                        <span class="badge bg-secondary">Generico</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($template->attivo)
                                        <span class="badge bg-success">Sì</span>
                                    @else
                                        <span class="badge bg-secondary">No</span>
                                    @endif
                                </td>
                                <td class="small text-muted">{{ \Illuminate\Support\Str::limit($template->contenuto, 80) }}</td>
                                <td>
                                    @if ($template->disegno !== null)
                                        <span class="badge {{ $template->attivo ? 'bg-success' : 'bg-secondary' }}">Disegnata</span>
                                    @elseif ($template->disegno_bozza !== null)
                                        <span class="badge bg-warning text-dark">Bozza</span>
                                    @else
                                        <span class="text-muted">Classica</span>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap">
                                    @can('update', $template)
                                    <a href="{{ route('tessere.disegno.modifica', $template) }}" class="btn btn-sm btn-outline-primary" title="Disegna la tessera" aria-label="Disegna la tessera">
                                        <i class="bi bi-palette"></i>
                                    </a>
                                    @if ($template->disegno !== null)
                                    <form method="POST" action="{{ route('tessere.disegno.classica', $template) }}" class="d-inline"
                                          data-conferma="Smettere di usare questo disegno? Resta come bozza.">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-secondary" title="Torna alla tessera classica" aria-label="Torna alla tessera classica"><i class="bi bi-arrow-counterclockwise"></i></button>
                                    </form>
                                    @endif
                                    @endcan
                                    @can('update', $template)
                                    <button type="button" class="btn btn-sm btn-outline-primary btn-edit-template"
                                            data-titolo="{{ $template->titolo }}"
                                            data-tipo-socio-id="{{ $template->tipo_socio_id }}"
                                            data-contenuto="{{ $template->contenuto }}"
                                            data-attivo="{{ $template->attivo ? '1' : '0' }}"
                                            data-disegno="{{ $template->disegno !== null || $template->disegno_bozza !== null ? '1' : '0' }}"
                                            data-update-url="{{ route('tessere.templates.update', $template) }}">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    @endcan
                                    @can('delete', $template)
                                    <form method="POST" action="{{ route('tessere.templates.destroy', $template) }}" class="d-inline"
                                          data-conferma="{{ $template->disegno !== null || $template->disegno_bozza !== null ? 'Eliminare questo template e il disegno della tessera, con le sue immagini?' : 'Eliminare questo template?' }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                    </form>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@can('create', \App\Models\TesseraTemplate::class)
{{-- Modal crea/modifica template --}}
<div class="modal fade" id="templateModal" tabindex="-1" aria-hidden="true" aria-labelledby="templateModalTitle">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="POST" action="{{ route('tessere.templates.store') }}" id="templateForm">
            @csrf
            <input type="hidden" name="_method" value="POST" id="templateFormMethod">
            <div class="modal-header">
                <h5 class="modal-title" id="templateModalTitle">Nuovo Template</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoTitolo">Titolo</label>
                        <input type="text" class="form-control" id="campoTitolo" name="titolo" maxlength="255" value="Template Tessera">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoTipoSocio">Tipo socio</label>
                        <select class="form-select" id="campoTipoSocio" name="tipo_socio_id">
                            <option value="">Generico (tutti i tipi)</option>
                            @foreach ($tipiSocio as $tipo)
                                <option value="{{ $tipo->id }}">{{ $tipo->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="campoContenuto">Contenuto <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="campoContenuto" name="contenuto" rows="8" required></textarea>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="campoAttivo" name="attivo" value="1" checked>
                    <label class="form-check-label" for="campoAttivo">Attivo</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endsection

@push('scripts')
<script @cspNonce>
(function() {
    'use strict';

    var storeUrl = @json(route('tessere.templates.store'));
    var modalEl = document.getElementById('templateModal');
    var modal = modalEl && window.bootstrap ? new bootstrap.Modal(modalEl) : null;
    var form = document.getElementById('templateForm');
    var methodField = document.getElementById('templateFormMethod');
    var title = document.getElementById('templateModalTitle');

    var nuovo = document.getElementById('btnNuovoTemplate');
    if (nuovo) nuovo.addEventListener('click', function() {
        form.action = storeUrl;
        methodField.value = 'POST';
        title.textContent = 'Nuovo Template';
        form.reset();
        document.getElementById('campoContenuto').required = true;
        if (modal) modal.show();
    });

    document.querySelectorAll('.btn-edit-template').forEach(function(btn) {
        btn.addEventListener('click', function() {
            form.action = btn.dataset.updateUrl;
            methodField.value = 'PUT';
            title.textContent = 'Modifica Template';
            document.getElementById('campoTitolo').value = btn.dataset.titolo || '';
            document.getElementById('campoTipoSocio').value = btn.dataset.tipoSocioId || '';
            document.getElementById('campoContenuto').value = btn.dataset.contenuto || '';
            // Un modello con il disegno può restare senza testo
            document.getElementById('campoContenuto').required = btn.dataset.disegno !== '1';
            document.getElementById('campoAttivo').checked = btn.dataset.attivo === '1';
            if (modal) modal.show();
        });
    });
})();
</script>
@endpush
