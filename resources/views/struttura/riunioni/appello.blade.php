@extends('layouts.app')

@section('title', 'Appello — '.$riunione->titolo)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <div>
        @can('view', $riunione)
            <a href="{{ route('riunioni.show', $riunione) }}" class="text-decoration-none small text-muted"><i class="bi bi-arrow-left me-1"></i>{{ $riunione->titolo }}</a>
        @else
            <a href="{{ route('tessere.checkin') }}" class="text-decoration-none small text-muted"><i class="bi bi-arrow-left me-1"></i>Check-in</a>
        @endcan
        <h1 class="h2 mb-0">Appello</h1>
        <div class="text-muted">{{ $riunione->organoLabel() }} del {{ $riunione->data_ora?->format('d/m/Y') }}</div>
    </div>
</div>

@include('partials.flash')

<div class="row g-4">
    <div class="col-lg-8">
        {{-- Lettura tessera: i lettori QR/barcode scrivono il codice e premono invio --}}
        @can('registraPresenze', $riunione)
        <form method="POST" action="{{ route('riunioni.appello.codice', $riunione) }}" class="card mb-3" id="formAppello">
            @csrf
            <div class="card-body">
                <label for="codiceAppello" class="form-label fw-semibold">Registra presenza</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-qr-code-scan"></i></span>
                    <input type="text" name="codice" id="codiceAppello" class="form-control" autocomplete="off" autofocus
                           placeholder="Leggi il QR della tessera, scrivi il numero tessera / socio o cerca per cognome" maxlength="255" required>
                    <button type="submit" class="btn btn-primary">Registra</button>
                </div>
                <div class="form-text">Dai 3 caratteri in su compaiono gli aventi diritto che corrispondono: scegli il socio e conferma.</div>
                {{-- Esiti delle letture registrate senza ricaricare la pagina (issue #51) --}}
                <div id="esitoAppello" class="mt-2" aria-live="polite"></div>
                <ul id="lettureAppello" class="list-unstyled small mb-0 mt-1"></ul>
            </div>
        </form>

        {{-- Appello da file del lettore (issue #66) --}}
        <details class="card mb-3" @if (session('esito_file') || $errors->has('file')) open @endif>
            <summary class="card-body py-2 fw-semibold"><i class="bi bi-file-earmark-arrow-up me-1"></i>Carica le letture da file</summary>
            <form method="POST" action="{{ route('riunioni.appello.file', $riunione) }}" enctype="multipart/form-data" class="card-body pt-0">
                @csrf
                <p class="small text-muted mb-2">File .txt o .csv esportato dal lettore: un codice per riga (nei .csv la prima colonna), al massimo {{ \App\Support\LettureDaFile::MAX_RIGHE }} righe. I codici ripetuti contano una volta.</p>
                <div class="input-group">
                    <input type="file" name="file" accept=".txt,.csv,text/plain,text/csv" class="form-control @error('file') is-invalid @enderror" required aria-label="File delle letture">
                    <button type="submit" class="btn btn-outline-primary"><i class="bi bi-upload me-1"></i>Carica</button>
                </div>
                @error('file')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            </form>
        </details>
        @include('partials.riepilogo-letture-file')
        @endcan

        <form method="GET" action="{{ route('riunioni.appello', $riunione) }}" class="row g-2 mb-3">
            <div class="col-md-6">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" name="search" class="form-control" placeholder="Cognome, nome o numero socio" value="{{ $search }}">
                </div>
            </div>
            <div class="col-md-3">
                <select name="filtro" class="form-select" aria-label="Filtro presenze">
                    <option value="tutti" @selected($filtro === 'tutti')>Tutti</option>
                    <option value="presenti" @selected($filtro === 'presenti')>Presenti</option>
                    <option value="non_presenti" @selected($filtro === 'non_presenti')>Non presenti</option>
                </select>
            </div>
            <div class="col-md-auto">
                <button type="submit" class="btn btn-outline-primary">Filtra</button>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Socio</th>
                        <th>N. socio</th>
                        <th>Voto</th>
                        <th>Presenza</th>
                        <th class="text-end"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($partecipanti as $p)
                        <tr data-socio-id="{{ $p->socio_id }}">
                            <td>
                                <div class="fw-semibold">{{ $p->socio?->cognome }} {{ $p->socio?->nome }}</div>
                                @if ($delegheRicevute->has($p->socio_id))
                                    <div class="small text-muted">Delegato da {{ $delegheRicevute[$p->socio_id]->map(fn ($d) => $d->delegante?->nome_completo)->join(', ') }}</div>
                                @endif
                                @if ($delegheDate->has($p->socio_id))
                                    <div class="small text-muted">Ha delegato {{ $delegheDate[$p->socio_id]->delegato?->nome_completo }}{{ $p->isPresente() ? ' (delega decaduta: presente di persona)' : '' }}</div>
                                @endif
                            </td>
                            <td class="tabular text-muted">{{ $p->socio?->numero_socio ?? '—' }}</td>
                            <td>
                                @if ($p->avente_diritto_voto)
                                    <span class="small">Sì</span>
                                @else
                                    <span class="small text-muted">Senza voto</span>
                                @endif
                            </td>
                            <td class="cella-presenza">
                                @if ($p->isPresente())
                                    <span class="text-success small"><i class="bi bi-check-circle me-1"></i>Presente{{ $p->presente_at ? ' dalle '.$p->presente_at->format('H:i') : '' }}</span>
                                @else
                                    <span class="text-muted small">Non presente</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @can('registraPresenze', $riunione)
                                <form method="POST" action="{{ route('riunioni.partecipanti.presenza', [$riunione, $p]) }}" class="d-inline">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="ritorno" value="appello">
                                    <input type="hidden" name="search" value="{{ $search }}">
                                    <input type="hidden" name="filtro" value="{{ $filtro }}">
                                    <input type="hidden" name="page" value="{{ $partecipanti->currentPage() }}">
                                    @if ($p->isPresente())
                                        <input type="hidden" name="stato" value="invitato">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Annulla presenza</button>
                                    @else
                                        <input type="hidden" name="stato" value="confermato">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Presente</button>
                                    @endif
                                </form>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-4">Nessun socio trovato.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $partecipanti->links() }}
    </div>

    <div class="col-lg-4">
        @include('struttura.riunioni._quorum', ['riunione' => $riunione, 'quorum' => $quorum])
    </div>
</div>
@endsection

@can('registraPresenze', $riunione)
@push('scripts')
<script src="{{ asset('assets/js/ricerca-soci-checkin.js') }}"></script>
<script src="{{ asset('assets/js/lettore-codici.js') }}"></script>
<script @cspNonce>
(function () {
    // Appello senza ricaricare la pagina (issue #51): le letture del lettore
    // USB vengono accodate e inviate via fetch, la risposta JSON aggiorna
    // riga, quorum e la lista delle ultime letture. Il socio scelto per nome
    // (issue #50) passa dalla stessa strada con socio_id.
    var form = document.getElementById('formAppello');
    var codice = document.getElementById('codiceAppello');
    if (!form || !window.LettoreCodici) return;

    var URL_REGISTRA = form.getAttribute('action');
    var CSRF = form.querySelector('input[name="_token"]').value;
    var esitoEl = document.getElementById('esitoAppello');
    var lettureEl = document.getElementById('lettureAppello');
    var CLASSI = { ok: 'success', dup: 'warning', err: 'danger' };

    function invia(dati) {
        return fetch(URL_REGISTRA, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
            credentials: 'same-origin',
            body: JSON.stringify(dati)
        })
            .then(function (r) { return r.json(); })
            .then(mostra)
            .catch(function () {
                mostra({ esito: 'err', messaggio: 'Errore di rete: la lettura non è stata registrata, riprova.' });
            });
    }

    function mostra(data) {
        var esito = CLASSI[data.esito] ? data.esito : 'err';
        lettore.segnala(esito);

        esitoEl.textContent = '';
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + CLASSI[esito] + ' py-2 mb-0';
        alert.textContent = data.messaggio || '';
        esitoEl.appendChild(alert);

        var voce = document.createElement('li');
        voce.className = 'text-' + CLASSI[esito];
        voce.textContent = new Date().toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) + ' · ' + (data.messaggio || '');
        lettureEl.insertBefore(voce, lettureEl.firstChild);
        while (lettureEl.children.length > 8) lettureEl.removeChild(lettureEl.lastChild);

        if (data.quorum) {
            var quorum = document.getElementById('quorum');
            if (quorum) quorum.outerHTML = data.quorum;
        }

        if (esito === 'ok' && data.socio_id) {
            var riga = document.querySelector('tr[data-socio-id="' + data.socio_id + '"] .cella-presenza');
            if (riga) {
                riga.textContent = '';
                var badge = document.createElement('span');
                badge.className = 'text-success small';
                badge.textContent = 'Presente' + (data.presente_dalle ? ' dalle ' + data.presente_dalle : '');
                riga.appendChild(badge);
            }
        }
    }

    var lettore = LettoreCodici.collega(codice, {
        onCodice: function (valore) { return invia({ codice: valore }); }
    });

    if (window.RicercaSociCheckin) {
        RicercaSociCheckin.collega(codice, {
            url: @json(route('riunioni.appello.cerca', $riunione)),
            onScelta: function (socio) {
                invia({ socio_id: socio.id }).then(function () { lettore.rifocalizza(); });
            }
        });
    }
})();
</script>
@endpush
@endcan
