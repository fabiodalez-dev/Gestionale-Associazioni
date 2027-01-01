@extends('layouts.app')

@section('title', $revisione->nome.' - '.session('app_name', config('app.name')))

@php
    $coloriEsito = [
        'trovata' => 'success',
        'fuori_posto' => 'warning',
        'in_prestito' => 'info',
        'sconosciuta' => 'danger',
        'ripetuta' => 'secondary',
    ];
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-clipboard-check me-2"></i>{{ $revisione->nome }}</h1>
            <p class="text-muted mb-0">
                @if ($revisione->isAperta())
                    <span class="badge bg-success">Aperta</span>
                @else
                    <span class="badge bg-secondary">Chiusa il {{ \App\Support\OraItaliana::di($revisione->chiusa_at)?->format('d/m/Y H:i') }}</span>
                    @if ($revisione->esito_mancanti === \App\Models\RevisioneInventario::MANCANTI_SEGNATI_PERSI)
                        <span class="badge bg-dark">Mancanti tolti dall'inventario</span>
                    @endif
                @endif
                @if ($revisione->sede) · Sede {{ $revisione->sede->nome }}@endif
                @if ($revisione->filtro_categoria) · Categoria {{ $revisione->filtro_categoria }}@endif
                @if ($revisione->filtroSpazio) · Spazio {{ $revisione->filtroSpazio->nome }}@endif
                @if ($revisione->filtro_ubicazione) · Ubicazione {{ $revisione->filtro_ubicazione }}@endif
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('revisioni-inventario.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Revisioni</a>
            <a href="{{ route('revisioni-inventario.report-pdf', $revisione) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a>
            <a href="{{ route('revisioni-inventario.report-csv', $revisione) }}" class="btn btn-outline-secondary"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
        </div>
    </div>

    {{-- Riepilogo calcolato dalle righe: attese = trovate + fuori posto + in prestito + mancanti --}}
    <div class="row g-2 mb-3" id="riepilogo">
        @foreach (['attese' => ['Attese', 'dark'], 'trovate' => ['Trovate', 'success'], 'fuori_posto' => ['Fuori posto', 'warning'], 'in_prestito' => ['In prestito', 'info'], 'mancanti' => ['Mancanti', 'danger']] as $chiave => [$label, $colore])
            <div class="col-6 col-md">
                <div class="card border-{{ $colore }}">
                    <div class="card-body py-2 text-center">
                        <div class="small text-muted">{{ $label }}</div>
                        <div class="fs-4 fw-bold text-{{ $colore }}" data-totale="{{ $chiave }}">{{ $riepilogo[$chiave] }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
    <p class="small text-muted">
        Letture registrate:
        @foreach ($letturePerEsito as $esito => $numero)
            <span class="badge bg-{{ $coloriEsito[$esito] ?? 'secondary' }}" data-letture="{{ $esito }}">{{ \App\Http\Controllers\SpaziRisorse\RevisioneInventarioController::etichetta($esito) }} {{ $numero }}</span>
        @endforeach
    </p>

    @if ($puoAggiornare)
        <div class="row g-3 mb-3">
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-header"><i class="bi bi-upc-scan me-1"></i>Leggi i codici</div>
                    <div class="card-body">
                        <div class="mb-2">
                            <label for="spazio_rilevato" class="form-label small">Spazio in cui stai contando</label>
                            <select id="spazio_rilevato" class="form-select form-select-sm">
                                <option value="">Non indicato (nessun controllo fuori posto)</option>
                                @foreach ($spazi as $sp)
                                    <option value="{{ $sp->id }}">{{ $sp->nome }}</option>
                                @endforeach
                            </select>
                        </div>
                        @include('partials.lettore-codici', ['id' => 'codice_revisione'])
                        <div id="esito-lettura" class="alert d-none mt-2 mb-2" role="status" aria-live="polite"></div>
                        <button type="button" class="btn btn-outline-primary btn-sm mt-2" id="btnFotocamera">
                            <i class="bi bi-camera me-1"></i>Usa la fotocamera
                        </button>
                        <div class="form-text" id="avviso-fotocamera">Ogni lettura conta un pezzo: tenendo l'etichetta inquadrata non si conta di nuovo. Per un altro pezzo con la stessa etichetta allontana la fotocamera e inquadrala di nuovo.</div>
                        <div id="qr-reader" class="mt-2" style="max-width:400px"></div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card mb-3">
                    <div class="card-header"><i class="bi bi-file-earmark-arrow-up me-1"></i>Importa da file</div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('revisioni-inventario.importa', $revisione) }}" enctype="multipart/form-data">
                            @csrf
                            <p class="small text-muted mb-2">File .txt o .csv del lettore, un codice per riga (nei .csv la prima colonna), al massimo {{ \App\Support\LettureDaFile::MAX_RIGHE }} righe.</p>
                            <div class="mb-2">
                                <input type="file" name="file" accept=".txt,.csv,text/plain,text/csv" class="form-control form-control-sm" required>
                            </div>
                            <div class="mb-2">
                                <select name="spazio_rilevato_id" class="form-select form-select-sm" aria-label="Spazio della conta">
                                    <option value="">Spazio non indicato</option>
                                    @foreach ($spazi as $sp)
                                        <option value="{{ $sp->id }}">{{ $sp->nome }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-upload me-1"></i>Importa</button>
                        </form>
                    </div>
                </div>
                <div class="card">
                    <div class="card-header"><i class="bi bi-lock me-1"></i>Chiudi la revisione</div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('revisioni-inventario.chiudi', $revisione) }}"
                              data-conferma="Chiudere la revisione? Dopo la chiusura non si possono più registrare letture.">
                            @csrf
                            @if ($puoSegnarePerse)
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="segna_perse" value="1" id="segna_perse">
                                    <label class="form-check-label small" for="segna_perse">
                                        Segna come persi i pezzi mancanti (se mancano tutti l'attrezzatura diventa "Perso", altrimenti si riduce la quantità)
                                    </label>
                                </div>
                            @endif
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-lock-fill me-1"></i>Chiudi revisione</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Codice</th>
                        <th>Nome</th>
                        <th>Spazio / ubicazione</th>
                        <th class="text-center">Attese</th>
                        <th class="text-center">Trovate</th>
                        <th class="text-center">Fuori posto</th>
                        <th class="text-center">In prestito</th>
                        <th class="text-center">Mancanti</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($righe as $riga)
                        <tr data-riga="{{ $riga->id }}">
                            <td><code>{{ $riga->codice_inventario ?: '-' }}</code></td>
                            <td>{{ $riga->nome }}@if ($riga->categoria) <span class="text-muted small">· {{ $riga->categoria }}</span>@endif</td>
                            <td>{{ $riga->spazio_nome ?: ($riga->ubicazione ?: '-') }}</td>
                            <td class="text-center">{{ $riga->attese }}</td>
                            <td class="text-center" data-campo="trovate">{{ $riga->trovate }}</td>
                            <td class="text-center" data-campo="fuori_posto">{{ $riga->fuori_posto }}</td>
                            <td class="text-center">{{ $riga->in_prestito }}</td>
                            <td class="text-center fw-bold {{ $riga->mancanti() > 0 ? 'text-danger' : 'text-success' }}" data-campo="mancanti">{{ $riga->mancanti() }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4">Nessuna attrezzatura nel perimetro di questa revisione.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($ultimeLetture->isNotEmpty())
        <h2 class="h6 mt-4 text-muted"><i class="bi bi-clock-history me-1"></i>Ultime letture</h2>
        <ul class="list-group list-group-flush small" id="ultime-letture">
            @foreach ($ultimeLetture as $l)
                <li class="list-group-item d-flex gap-2">
                    <span class="badge bg-{{ $coloriEsito[$l->esito] ?? 'secondary' }}">{{ \App\Http\Controllers\SpaziRisorse\RevisioneInventarioController::etichetta($l->esito) }}</span>
                    <code>{{ $l->codice }}</code>
                    <span class="flex-grow-1">{{ $l->riga?->nome }}</span>
                    <span class="text-muted">{{ $l->sorgente }} · {{ \App\Support\OraItaliana::di($l->created_at)?->format('H:i') }}</span>
                </li>
            @endforeach
        </ul>
    @endif
@endsection

@if ($puoAggiornare)
    @push('scripts')
    <script src="{{ asset('assets/vendor/html5-qrcode/html5-qrcode.min.js') }}"></script>
    <script @cspNonce>
    (function () {
        'use strict';
        var URL_LETTURE = @json(route('revisioni-inventario.letture', $revisione));
        var CSRF = @json(csrf_token());
        var COLORI = @json($coloriEsito);
        var spazio = document.getElementById('spazio_rilevato');
        var esitoEl = document.getElementById('esito-lettura');
        var scanner = null;
        var ultimoCodice = '';
        var ultimoVisto = 0;
        // Lo stesso codice conta di nuovo solo dopo essere uscito
        // dall'inquadratura per almeno questo tempo
        var PAUSA_STESSO_CODICE = 1500;

        function mostraEsito(colore, testo) {
            esitoEl.className = 'alert alert-' + colore + ' mt-2 mb-2';
            esitoEl.textContent = testo;
        }

        function aggiorna(data) {
            if (data.riepilogo) {
                Object.keys(data.riepilogo).forEach(function (k) {
                    var el = document.querySelector('[data-totale="' + k + '"]');
                    if (el) el.textContent = data.riepilogo[k];
                });
            }
            if (data.riga) {
                var tr = document.querySelector('tr[data-riga="' + data.riga.id + '"]');
                if (tr) {
                    ['trovate', 'fuori_posto', 'mancanti'].forEach(function (c) {
                        var td = tr.querySelector('[data-campo="' + c + '"]');
                        if (td) td.textContent = data.riga[c];
                    });
                }
            }
        }

        function invia(codice, sorgente) {
            fetch(URL_LETTURE, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ codice: codice, sorgente: sorgente, spazio_rilevato_id: spazio.value || null })
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        mostraEsito('danger', data.error || (data.message || 'Lettura non registrata.'));
                        return;
                    }
                    var nome = data.riga ? data.riga.nome + ' — ' : '';
                    mostraEsito(COLORI[data.esito] || 'secondary', codice + ': ' + nome + data.messaggio);
                    aggiorna(data);
                })
                .catch(function () { mostraEsito('danger', 'Errore di rete: verifica la connessione e riprova.'); });
        }

        document.addEventListener('codice-letto', function (e) {
            invia(e.detail.codice, e.detail.sorgente === 'camera' ? 'camera' : 'usb');
        });

        document.getElementById('btnFotocamera').addEventListener('click', function () {
            if (scanner) return;
            scanner = new Html5Qrcode('qr-reader');
            scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 250, height: 150 } }, function (testo) {
                // La fotocamera rilegge lo stesso codice più volte al secondo e
                // ogni lettura conta un pezzo: finché l'etichetta resta
                // inquadrata non si conta di nuovo (ogni rilettura sposta in
                // avanti l'ultimo avvistamento). Per un altro pezzo con la
                // stessa etichetta la si toglie dall'inquadratura e la si
                // inquadra di nuovo.
                var adesso = Date.now();
                var stesso = testo === ultimoCodice;
                var ancoraInquadrato = stesso && adesso - ultimoVisto < PAUSA_STESSO_CODICE;
                ultimoCodice = testo;
                ultimoVisto = adesso;
                if (ancoraInquadrato) return;
                document.dispatchEvent(new CustomEvent('codice-letto', { detail: { codice: testo, sorgente: 'camera' } }));
            }, function () {}).catch(function () {
                scanner = null;
                mostraEsito('warning', 'Fotocamera non disponibile: usa il lettore USB o scrivi il codice.');
            });
        });
    })();
    </script>
    @endpush
@endif
