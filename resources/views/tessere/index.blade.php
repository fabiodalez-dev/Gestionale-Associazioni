@extends('layouts.app')

@section('title', 'Gestione Tessere')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-credit-card-2-front me-2"></i>Gestione Tessere</h1>
    <div class="btn-toolbar gap-2">
        <a href="{{ route('tessere.templates.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-file-text me-1"></i>Template
        </a>
        <a href="{{ route('tessere.checkin') }}" class="btn btn-outline-secondary">
            <i class="bi bi-qr-code-scan me-1"></i>Check-in
        </a>
        {{-- Stampa massiva (f.4 piano Vita sociale — modulo rinnovi): PDF unico con i filtri correnti --}}
        <div class="btn-group">
            <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-printer me-1"></i>Stampa PDF
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                @foreach ($formatiStampa as $valoreFormato => $etichettaFormato)
                <li>
                    <a class="dropdown-item" target="_blank" rel="noopener" data-link-filtrato
                       href="{{ route('tessere.stampa-massiva', ['anno' => $anno, 'search' => $search, 'stato' => $stato, 'formato' => $valoreFormato]) }}">
                        {{ $etichettaFormato }}
                    </a>
                </li>
                @endforeach
            </ul>
        </div>
        <a href="{{ route('tessere.export', ['anno' => $anno, 'search' => $search, 'stato' => $stato]) }}" class="btn btn-outline-secondary" data-link-filtrato>
            <i class="bi bi-download me-1"></i>CSV
        </a>
        @include('soci.modelli-esportazione._menu', ['rotta' => 'tessere.export', 'parametri' => ['anno' => $anno, 'search' => $search, 'stato' => $stato]])
        @can('create', \App\Models\Tessera::class)
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#generaMassivoModal">
            <i class="bi bi-stack me-1"></i>Genera Tessere {{ $annoSociale->etichetta($annoCorrente) }}
        </button>
        <button type="button" class="btn btn-primary" id="btnNuovaTessera">
            <i class="bi bi-plus-lg me-1"></i>Nuova Tessera
        </button>
        @endcan
    </div>
</div>

{{-- Tessere doppie da prima del vincolo socio/anno (issue #21) --}}
@if ($doppioniTessere !== null)
<div class="alert alert-warning" role="alert" id="avvisoTessereDoppie">
    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Tessere doppie da sistemare</div>
    <p class="mb-2 small">
        Questi soci hanno più tessere valide nello stesso anno, emesse prima dell'aggiornamento o importate dal vecchio
        gestionale. Annulla, elimina o correggi l'anno delle tessere in più: appena non ne resta nessuna, il controllo
        "una sola tessera valida per socio e anno" vale anche per loro, da solo.
    </p>
    @if ($doppioniTessere['visibili']->isNotEmpty())
        <ul class="mb-0 small">
            @foreach ($doppioniTessere['visibili'] as $doppione)
                <li>
                    <a href="{{ route('tessere.index', ['anno' => $doppione->anno, 'search' => trim((string) strtok($doppione->numeri, ','))]) }}">{{ $doppione->nominativo }}</a>,
                    anno {{ $annoSociale->scritto((int) $doppione->anno) }}: tessere {{ $doppione->numeri }}
                    @if (($doppione->altre_associazioni ?? 0) > 0)
                        (più {{ $doppione->altre_associazioni }} registrata sotto un'altra associazione: va sistemata da lì)
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if ($doppioniTessere['cestino'] > 0)
        <p class="mb-0 mt-1 small">
            {{ $doppioniTessere['cestino'] }} {{ $doppioniTessere['cestino'] === 1 ? 'caso riguarda un socio' : 'casi riguardano soci' }} nel cestino:
            ripristina il socio dal cestino e correggi le sue tessere, altrimenti il controllo resta spento.
        </p>
    @endif
    @if ($doppioniTessere['altri'] > 0)
        <p class="mb-0 mt-1 small text-muted">
            Altri {{ $doppioniTessere['altri'] }} casi riguardano soci che non vedi da qui (altre associazioni o sedi).
        </p>
    @endif
</div>
@endif

{{-- Filtri --}}
<form method="GET" action="{{ route('tessere.index') }}" id="filtriForm" data-ajax-filter class="card mb-3">
    <div class="card-body row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label" for="filtroAnno">Anno</label>
            <select class="form-select" id="filtroAnno" name="anno">
                @foreach ($anni as $a)
                    <option value="{{ $a }}" @selected($a === $anno)>{{ $annoSociale->etichetta($a) }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-md-5">
            <label class="form-label" for="filtroSearch">Ricerca</label>
            <input type="text" class="form-control" id="filtroSearch" name="search" value="{{ $search }}"
                   placeholder="Nome, cognome, numero socio o tessera...">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label" for="filtroStato">Stato</label>
            <select class="form-select" id="filtroStato" name="stato">
                <option value="all" @selected($stato === 'all')>Tutti</option>
                @foreach (\App\Models\Tessera::STATI as $s)
                    <option value="{{ $s }}" @selected($stato === $s)>{{ $s }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <button type="submit" class="btn btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Filtra</button>
        </div>
    </div>
</form>

{{-- Viste salvate (f.5 piano "Gestione 2" — modulo operativita) --}}
<div class="mb-3">
    @includeIf('operativita._viste-salvate', ['scope' => 'tessere', 'vsRoute' => 'tessere.index', 'vsRouteParams' => []])
</div>

{{-- Grafici aggregati --}}
<div id="graficiTessere">
    @include('tessere.partials.grafici', ['annoScritto' => $annoSociale->scritto($anno)])
</div>

{{-- Lista --}}
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>Tessere <span id="annoTitolo">{{ $annoSociale->scritto($anno) }}</span></span>
        <span class="badge bg-primary" id="countBadge">{{ $tessere->count() }}</span>
    </div>
    @can('inviare', \App\Models\Tessera::class)
        <form method="POST" action="{{ route('tessere.invia-scelte') }}" id="inviaTessereForm" class="card-body py-2 border-bottom d-none"
              data-conferma="Inviare per email le tessere scelte?" aria-live="polite">
            @csrf
            <span class="fw-semibold me-2"><i class="bi bi-check2-square me-1"></i><span id="tessereScelte">0</span> selezionate</span>
            <button type="submit" class="btn btn-primary"><i class="bi bi-envelope me-1"></i>Invia per email</button>
        </form>
    @endcan
    <div class="card-body" id="risultatiContainer">
        @include('tessere.partials.risultati', ['tessere' => $tessere, 'sogliaInScadenza' => $sogliaInScadenza])
    </div>
</div>

{{-- Creare o modificare: «inviare» chiede il permesso di modifica senza una tessera precisa --}}
@canany(['create', 'inviare'], \App\Models\Tessera::class)
{{-- Modal crea/modifica tessera --}}
<div class="modal fade" id="tesseraModal" tabindex="-1" aria-hidden="true" aria-labelledby="tesseraModalTitle">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route('tessere.store') }}" id="tesseraForm">
            @csrf
            <input type="hidden" name="_method" value="POST" id="tesseraFormMethod">
            <div class="modal-header">
                <h5 class="modal-title" id="tesseraModalTitle">Nuova Tessera</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="campoSocio">Socio <span class="text-danger">*</span></label>
                    <select class="form-select" id="campoSocio" name="socio_id" required>
                        <option value="">-- Seleziona socio --</option>
                        @foreach ($sociAttivi as $socio)
                            <option value="{{ $socio->id }}">{{ $socio->cognome }} {{ $socio->nome }} ({{ $socio->numero_socio }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoNumero">Numero tessera <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="campoNumero" name="numero_tessera" maxlength="50" required
                               value="{{ $numeroSuggerito }}">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoAnno">Anno validità <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="campoAnno" name="anno_validita" min="2000" max="2100" required
                               value="{{ $annoCorrente }}">
                        @if ($annoSociale->stagionale())
                            <div class="form-text">Anno in cui comincia {{ $annoSociale->nomeConArticolo() }}: {{ $annoCorrente }} = {{ $annoSociale->nome() }} {{ $annoSociale->etichetta($annoCorrente) }}.</div>
                        @endif
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoEmissione">Data emissione <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="campoEmissione" name="data_emissione" required
                               value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoScadenza">Data scadenza</label>
                        <input type="date" class="form-control" id="campoScadenza" name="data_scadenza"
                               value="{{ $scadenzaSuggerita }}">
                        <div class="form-text">Se vuota, calcolata dal tipo scadenza.</div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="campoStato">Stato</label>
                        <select class="form-select" id="campoStato" name="stato">
                            <option value="Attiva">Attiva</option>
                            <option value="Sospesa">Sospesa</option>
                            <option value="Annullata">Annullata</option>
                        </select>
                        <div class="form-text">"Scaduta" è derivato dalla data di scadenza.</div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Tipo scadenza</label>
                        <div>
                            <span class="badge bg-light text-dark border">{{ [\App\Models\Tessera::TIPO_SCADENZA_STAGIONE => 'Stagione sportiva', \App\Models\Tessera::TIPO_SCADENZA_SOCIALE => 'Anno sociale'][$tipoScadenza] ?? ucfirst($tipoScadenza) }}</span>
                            <div class="form-text">Impostazione dell'associazione (non modificabile).</div>
                        </div>
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="campoEvento">Evento di creazione</label>
                    <select class="form-select" id="campoEvento" name="evento_creazione_id">
                        <option value="">-- Nessun evento --</option>
                        @foreach ($eventi as $evento)
                            <option value="{{ $evento->id }}">{{ $evento->titolo }} ({{ $evento->data_evento?->format('d/m/Y') }})</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
@endcanany

@can('create', \App\Models\Tessera::class)
{{-- Modal generazione massiva --}}
<div class="modal fade" id="generaMassivoModal" tabindex="-1" aria-hidden="true" aria-labelledby="generaMassivoModal-titolo">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route('tessere.genera-massivo') }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="generaMassivoModal-titolo">Genera Tessere {{ $annoSociale->etichetta($annoCorrente) }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <p>Verrà generata una tessera per ogni socio <strong>Attivo</strong> che non ha ancora
                   una tessera per {{ $annoSociale->nomeConArticolo() }} <strong>{{ $annoSociale->etichetta($annoCorrente) }}</strong>. Chi è stato ammesso direttamente per l'anno dopo resta fuori.</p>
                <input type="hidden" name="anno_validita" value="{{ $annoCorrente }}">
                <div class="mb-2">
                    <label class="form-label" for="campoEventoMassivo">Evento di creazione (opzionale)</label>
                    <select class="form-select" id="campoEventoMassivo" name="evento_creazione_id">
                        <option value="">-- Nessun evento --</option>
                        @foreach ($eventi as $evento)
                            <option value="{{ $evento->id }}">{{ $evento->titolo }} ({{ $evento->data_evento?->format('d/m/Y') }})</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-stack me-1"></i>Genera</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endsection

@push('scripts')
<script src="{{ asset('assets/vendor/chartjs/chart.umd.min.js') }}"></script>
<script @cspNonce>
(function() {
    'use strict';

    var indexUrl = @json(route('tessere.index'));
    var storeUrl = @json(route('tessere.store'));
    var brand = '#0D9488';

    // ---- Grafici ----
    var grafici = [];
    // Chi sta leggendo i numeri in tabella non la deve riaprire a ogni filtro
    var tabelleAperte = [];
    function disegnaGrafici() {
        var dati = document.querySelector('#graficiTessere [data-aggregati]');
        if (!dati || !window.Chart) return;
        var aggregati = JSON.parse(dati.dataset.aggregati);
        var labels = aggregati.map(function(r) { return r.tipo; });
        grafici = [new Chart(document.getElementById('chartTesserati'), {
            type: 'bar',
            data: { labels: labels, datasets: [{ label: 'Tesserati', data: aggregati.map(function(r) { return r.cnt; }), backgroundColor: brand }] },
            options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
        }), new Chart(document.getElementById('chartRicavi'), {
            type: 'bar',
            data: { labels: labels, datasets: [{ label: 'Ricavi (€)', data: aggregati.map(function(r) { return r.ricavi; }), backgroundColor: '#A7DCD5' }] },
            options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
        })];
    }
    disegnaGrafici();

    // ---- Ricerca AJAX (debounce 300ms) ----
    var searchInput = document.getElementById('filtroSearch');
    var annoSelect = document.getElementById('filtroAnno');
    var statoSelect = document.getElementById('filtroStato');
    var container = document.getElementById('risultatiContainer');
    var countBadge = document.getElementById('countBadge');
    var debounceTimer = null;
    var richiesta = null;
    // Firefox interrompe la ricerca quando si va su un'altra pagina: non è un errore
    var inUscita = false;
    window.addEventListener('beforeunload', function() { inUscita = true; });

    // Stampa, esportazioni e vista da salvare seguono l'elenco che si vede
    function allineaFiltri(params) {
        document.querySelectorAll('[data-link-filtrato], [data-modello-esportazione]').forEach(function(link) {
            var url = new URL(link.href);
            params.forEach(function(valore, chiave) { url.searchParams.set(chiave, valore); });
            link.href = url.toString();
        });
        document.querySelectorAll('[data-filtro-vista]').forEach(function(campo) {
            campo.value = params.get(campo.dataset.filtroVista) || '';
        });
    }

    function refreshList() {
        // Vale solo l'ultima ricerca: una risposta lenta non copre quella nuova
        clearTimeout(debounceTimer);
        inUscita = false;
        if (richiesta) richiesta.abort();
        var mia = richiesta = new AbortController();
        var params = new URLSearchParams({
            anno: annoSelect.value,
            search: searchInput.value,
            stato: statoSelect.value
        });

        fetch(indexUrl + '?' + params.toString() + '&ajax=1', { headers: { 'Accept': 'application/json' }, signal: mia.signal })
            .then(function(r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
            .then(function(data) {
                container.innerHTML = data.html; // markup renderizzato (ed escapato) server-side
                if (countBadge) countBadge.textContent = data.count;
                document.getElementById('annoTitolo').textContent = data.anno;
                grafici.forEach(function(grafico) { grafico.destroy(); });
                grafici = [];
                var riquadro = document.getElementById('graficiTessere');
                var tabelle = Array.from(riquadro.querySelectorAll('details'));
                // Senza risultati non ci sono grafici: si ricorda com'erano prima
                if (tabelle.length) tabelleAperte = tabelle.map(function(d) { return d.open; });
                riquadro.innerHTML = data.grafici; // come l'elenco
                riquadro.querySelectorAll('details').forEach(function(d, i) { d.open = tabelleAperte[i] === true; });
                disegnaGrafici();
                allineaFiltri(params);
                bindEditButtons();
                contaScelte();
                history.replaceState(null, '', indexUrl + '?' + params.toString());
            })
            .catch(function() { if (!mia.signal.aborted && !inUscita) document.getElementById('filtriForm').submit(); });
    }

    searchInput.addEventListener('input', function() {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(refreshList, 300);
    });
    annoSelect.addEventListener('change', refreshList);
    statoSelect.addEventListener('change', refreshList);

    // ---- Tessere scelte da inviare (l'elenco viene rimpiazzato dai filtri) ----
    var formInvio = document.getElementById('inviaTessereForm');

    function contaScelte() {
        if (!formInvio) return;
        var scelte = container.querySelectorAll('.tessera-check:checked').length;
        document.getElementById('tessereScelte').textContent = String(scelte);
        formInvio.classList.toggle('d-none', scelte === 0);
    }

    container.addEventListener('change', function(e) {
        if (e.target.id === 'tutteTessere') {
            container.querySelectorAll('.tessera-check').forEach(function(c) { c.checked = e.target.checked; });
        }
        if (e.target.id === 'tutteTessere' || e.target.classList.contains('tessera-check')) contaScelte();
    });
    // Tornando indietro il browser può ripristinare le caselle
    contaScelte();

    // ---- Modal crea/modifica ----
    var modalEl = document.getElementById('tesseraModal');
    var modal = modalEl && window.bootstrap ? new bootstrap.Modal(modalEl) : null;
    var form = document.getElementById('tesseraForm');
    var methodField = document.getElementById('tesseraFormMethod');
    var title = document.getElementById('tesseraModalTitle');

    // Chi può solo modificare non ha il pulsante
    var nuova = document.getElementById('btnNuovaTessera');
    if (nuova) nuova.addEventListener('click', function() {
        form.action = storeUrl;
        methodField.value = 'POST';
        title.textContent = 'Nuova Tessera';
        form.reset();
        if (modal) modal.show();
    });

    function bindEditButtons() {
        document.querySelectorAll('.btn-edit-tessera').forEach(function(btn) {
            btn.addEventListener('click', function() {
                form.action = btn.dataset.updateUrl;
                methodField.value = 'PUT';
                title.textContent = 'Modifica Tessera ' + btn.dataset.numero;
                document.getElementById('campoSocio').value = btn.dataset.socioId || '';
                document.getElementById('campoNumero').value = btn.dataset.numero || '';
                document.getElementById('campoAnno').value = btn.dataset.anno || '';
                document.getElementById('campoEmissione').value = btn.dataset.emissione || '';
                document.getElementById('campoScadenza').value = btn.dataset.scadenza || '';
                document.getElementById('campoStato').value = ['Attiva','Sospesa','Annullata'].indexOf(btn.dataset.stato) !== -1 ? btn.dataset.stato : 'Attiva';
                document.getElementById('campoEvento').value = btn.dataset.eventoId || '';
                if (modal) modal.show();
            });
        });
    }

    bindEditButtons();
})();
</script>
@endpush
