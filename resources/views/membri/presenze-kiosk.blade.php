{{-- Kiosk delle presenze in sede (issue #49), dal kiosk di check-in degli eventi.
     Tre modi di registrare l'ingresso: tessera (QR o codice), ricerca del socio
     per nome, ospite. Con più sedi chiede prima quale (tenuta in sessione). --}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Presenze in sede{{ $sede ? ' — '.$sede->nome : '' }}</title>
    <meta name="theme-color" content="#0D9488">
    <link rel="apple-touch-icon" href="{{ asset('assets/icons/icon-192.png') }}">
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <style>
        :root { --brand: #0D9488; }
        html, body { height: 100%; }
        body {
            background: #111; color: #fff;
            min-height: 100vh; min-height: 100dvh;
            display: flex; flex-direction: column;
        }
        .kiosk-header {
            background: var(--brand); color: #fff; padding: 14px 22px;
            display: flex; justify-content: space-between; align-items: center; gap: 12px;
        }
        .kiosk-header .titolo { font-size: 1.3rem; font-weight: 700; margin: 0; }
        .kiosk-header .sotto { font-size: .9rem; opacity: .9; }
        .kiosk-counter { text-align: right; line-height: 1.1; }
        .kiosk-counter .num { font-size: 2.4rem; font-weight: 800; }
        .kiosk-counter .lbl { font-size: .8rem; text-transform: uppercase; letter-spacing: .06em; opacity: .9; }

        .kiosk-main { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 18px; padding: 18px; }
        .kiosk-pannello { width: 100%; max-width: 560px; }
        .kiosk-tabs .nav-link { color: #ccc; font-size: 1.05rem; }
        .kiosk-tabs .nav-link.active { background: var(--brand); color: #fff; }
        #qr-reader { width: 100%; max-width: 480px; margin: 0 auto; border-radius: 16px; overflow: hidden; background: #000; }
        .kiosk-hint { color: #aaa; font-size: 1rem; text-align: center; }
        .kiosk-input { font-size: 1.3rem; padding: .7rem 1rem; }
        .risultati-ricerca .list-group-item { font-size: 1.15rem; cursor: pointer; }
        .risultati-ricerca .list-group-item small { color: #666; }
        .sede-scelta .btn { font-size: 1.3rem; padding: 1rem; }

        .kiosk-footer { padding: 10px 22px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .kiosk-footer a, .kiosk-footer button { color: #888; font-size: .85rem; text-decoration: none; background: none; border: 0; }

        .kiosk-result {
            position: fixed; inset: 0; z-index: 9999;
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            text-align: center; padding: 32px; animation: kioskFade .15s ease;
        }
        .kiosk-result .icon { font-size: 7rem; }
        .kiosk-result .name { font-size: 2.6rem; font-weight: 800; margin-top: 10px; }
        .kiosk-result .msg { font-size: 1.4rem; margin-top: 8px; opacity: .95; }
        .kiosk-result.ok { background: #198754; color: #fff; }
        .kiosk-result.dup { background: #ffc107; color: #222; }
        .kiosk-result.err { background: #dc3545; color: #fff; }
        @keyframes kioskFade { from { opacity: 0; } to { opacity: 1; } }
    </style>
    @include('partials.contorno-tastiera')
    @include('partials.pwa')
</head>
<body>

<header class="kiosk-header">
    <div>
        <h1 class="titolo"><i class="bi bi-door-open me-2"></i>Presenze in sede</h1>
        <div class="sotto">
            {{ $sede?->nome ?? ($sedi->isEmpty() ? 'Sede unica' : 'Scegli la sede') }} · {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}
        </div>
    </div>
    <div class="kiosk-counter">
        <div class="num" id="kioskCounter">{{ $oggi }}</div>
        <div class="lbl">ingressi oggi</div>
    </div>
</header>

<main class="kiosk-main">
@if ($deveScegliereSede)
    <div class="kiosk-pannello sede-scelta">
        <p class="kiosk-hint">In quale sede si trova questo kiosk?</p>
        <form method="POST" action="{{ route('presenze-sede.sede') }}" class="d-grid gap-2">
            @csrf
            @foreach ($sedi as $s)
                <button type="submit" name="sede_id" value="{{ $s->id }}" class="btn btn-outline-light">{{ $s->nome }}</button>
            @endforeach
        </form>
    </div>
@else
    <div class="kiosk-pannello">
        <ul class="nav nav-pills nav-fill kiosk-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tabTessera" type="button" role="tab" id="btnTabTessera"><i class="bi bi-qr-code-scan me-1"></i>Tessera</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tabNome" type="button" role="tab" id="btnTabNome"><i class="bi bi-search me-1"></i>Cerca per nome</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tabOspite" type="button" role="tab" id="btnTabOspite"><i class="bi bi-person-plus me-1"></i>Ospite</button>
            </li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="tabTessera" role="tabpanel">
                <div id="qr-reader"></div>
                <form id="formCodice" class="mt-3" autocomplete="off">
                    <label for="codiceTessera" class="kiosk-hint d-block mb-1">Inquadra il QR della tessera, oppure scrivi il numero di tessera o di socio</label>
                    <div class="input-group">
                        <input type="text" id="codiceTessera" class="form-control kiosk-input" inputmode="text" autocomplete="off">
                        <button class="btn btn-light" type="submit">Registra</button>
                    </div>
                </form>
            </div>

            <div class="tab-pane fade" id="tabNome" role="tabpanel">
                <label for="cercaSocio" class="kiosk-hint d-block mb-1">Cognome, nome, email, telefono o numero socio (almeno 3 caratteri)</label>
                <input type="search" id="cercaSocio" class="form-control kiosk-input" autocomplete="off">
                <div class="list-group risultati-ricerca mt-2" id="risultatiRicerca" role="group" aria-label="Soci trovati"></div>
                <div class="visually-hidden" id="statoRicerca" role="status"></div>
                <div class="d-none mt-3" id="confermaSocio">
                    <div class="kiosk-hint mb-2">Confermi l'ingresso di <strong id="socioScelto" class="text-white"></strong>?</div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-success btn-lg flex-fill" id="btnConfermaSocio">Registra ingresso</button>
                        <button type="button" class="btn btn-outline-light btn-lg" id="btnAnnullaSocio">Annulla</button>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade" id="tabOspite" role="tabpanel">
                <form id="formOspite" autocomplete="off">
                    <label for="nomeOspite" class="kiosk-hint d-block mb-1">Nome e cognome dell'ospite</label>
                    <input type="text" id="nomeOspite" class="form-control kiosk-input mb-2" maxlength="150" required>
                    <label for="motivoOspite" class="kiosk-hint d-block mb-1">Motivo della visita (facoltativo)</label>
                    <input type="text" id="motivoOspite" class="form-control kiosk-input mb-3" maxlength="255">
                    <button type="submit" class="btn btn-success btn-lg w-100">Registra ospite</button>
                </form>
            </div>
        </div>
    </div>
@endif
</main>

<footer class="kiosk-footer">
    <a href="{{ $puoRiepilogo ? route('presenze-sede.index') : route('dashboard') }}"><i class="bi bi-box-arrow-left me-1"></i>Esci dal kiosk</a>
    @if ($sedi->count() > 1 && ! $deveScegliereSede)
        <form method="POST" action="{{ route('presenze-sede.sede') }}" class="d-flex gap-2 align-items-center">
            @csrf
            <select name="sede_id" class="form-select form-select-sm bg-dark text-light border-secondary" aria-label="Cambia sede">
                @foreach ($sedi as $s)
                    <option value="{{ $s->id }}" @selected($sede && $s->id === $sede->id)>{{ $s->nome }}</option>
                @endforeach
            </select>
            <button type="submit">Cambia sede</button>
        </form>
    @endif
    <button type="button" id="btnFullscreen"><i class="bi bi-arrows-fullscreen me-1"></i>Schermo intero</button>
</footer>

<div id="kioskResult" class="kiosk-result d-none" role="alert" aria-live="assertive"></div>

<script src="{{ asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
@unless ($deveScegliereSede)
<script src="{{ asset('assets/vendor/html5-qrcode/html5-qrcode.min.js') }}"></script>
<script src="{{ asset('assets/js/ricerca-soci-checkin.js') }}"></script>
<script @cspNonce>
(function () {
    'use strict';

    var STORE_URL = @json(route('presenze-sede.store'));
    var CERCA_URL = @json(route('presenze-sede.cerca'));
    var CSRF = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var RESET_MS = 3000;

    var counterEl = document.getElementById('kioskCounter');
    var resultEl = document.getElementById('kioskResult');
    var scanCooldown = false;
    var resetTimer = null;

    // ---- Tessera: scanner continuo + codice digitato ----
    var scanner = new Html5Qrcode('qr-reader');
    scanner.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 260, height: 260 } },
        function (text) {
            if (scanCooldown) return;
            scanCooldown = true;
            registraCodice(text);
        },
        function () {}
    ).catch(function () {
        var el = document.getElementById('qr-reader');
        el.textContent = '';
        var warn = document.createElement('div');
        warn.className = 'alert alert-warning m-3';
        warn.textContent = 'Fotocamera non disponibile: scrivi il numero di tessera qui sotto.';
        el.appendChild(warn);
    });

    document.getElementById('formCodice').addEventListener('submit', function (e) {
        e.preventDefault();
        var input = document.getElementById('codiceTessera');
        var valore = input.value.trim();
        input.value = '';
        if (valore) registraCodice(valore);
    });

    // QR della tessera (URL di verifica o uuid) oppure numero digitato
    function registraCodice(text) {
        var raw = text;
        try {
            var url = new URL(text);
            raw = url.searchParams.get('t') || '';
            if (!raw) {
                var m = url.pathname.match(/verifica-tessera\/([a-f0-9-]{36})/i);
                raw = m ? m[1] : '';
            }
        } catch (e) { /* non è un URL */ }

        if (!raw) { mostra('err', 'bi-x-circle-fill', 'Non valido', 'QR non riconosciuto.'); return; }

        if (/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(raw)) {
            invia({ metodo: 'tessera', tessera_id: raw });
        } else {
            invia({ metodo: 'tessera', numero_tessera: raw, numero_socio: raw });
        }
    }

    // ---- Ricerca per nome ----
    var cercaEl = document.getElementById('cercaSocio');
    var risultatiEl = document.getElementById('risultatiRicerca');
    var statoEl = document.getElementById('statoRicerca');
    var confermaEl = document.getElementById('confermaSocio');
    var sceltoEl = document.getElementById('socioScelto');
    var socioId = null;
    var debounce = null;
    var ricerca = 0;
    // Subito dopo un aggiornamento il browser può avere ancora il file di prima
    var aiuto = window.RicercaSociCheckin || {};

    // Una risposta in arrivo non deve rifare la lista mentre ci si è dentro, né riaprirla
    function interrompi() {
        clearTimeout(debounce);
        ricerca++;
    }
    risultatiEl.addEventListener('focusin', interrompi);

    cercaEl.addEventListener('input', function () {
        interrompi();
        socioId = null;
        confermaEl.classList.add('d-none');
        var q = cercaEl.value.trim();
        if (q.length < 3) { svuotaRisultati(); return; }
        var numero = ricerca;
        debounce = setTimeout(function () {
            fetch(CERCA_URL + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (numero === ricerca) mostraRisultati(data.risultati || []);
                })
                .catch(function () {});
        }, 250);
    });

    function svuotaRisultati() {
        interrompi();
        risultatiEl.textContent = '';
        statoEl.textContent = '';
    }
    if (aiuto.frecce) aiuto.frecce(cercaEl, risultatiEl, svuotaRisultati);

    function mostraRisultati(lista) {
        risultatiEl.textContent = '';
        statoEl.textContent = aiuto.quanti ? aiuto.quanti(lista.length) : '';
        if (!lista.length) {
            var vuoto = document.createElement('div');
            vuoto.className = 'list-group-item';
            vuoto.textContent = 'Nessun socio trovato.';
            risultatiEl.appendChild(vuoto);
            return;
        }
        lista.forEach(function (s) {
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action';
            item.textContent = s.nome + (s.numero_socio ? ' · n. ' + s.numero_socio : '');
            if (s.contatto) {
                var small = document.createElement('small');
                small.className = 'd-block';
                small.textContent = s.contatto;
                item.appendChild(small);
            }
            item.addEventListener('click', function () {
                socioId = s.id;
                sceltoEl.textContent = s.nome;
                svuotaRisultati();
                confermaEl.classList.remove('d-none');
                // Il pulsante appena premuto non c'è più: si continua da «Registra ingresso»
                document.getElementById('btnConfermaSocio').focus();
            });
            risultatiEl.appendChild(item);
        });
    }

    document.getElementById('btnConfermaSocio').addEventListener('click', function () {
        if (!socioId) return;
        invia({ metodo: 'nome', socio_id: socioId });
        socioId = null;
        cercaEl.value = '';
        confermaEl.classList.add('d-none');
        // Il pulsante si nasconde: si torna al campo, pronti per il prossimo
        cercaEl.focus();
    });
    document.getElementById('btnAnnullaSocio').addEventListener('click', function () {
        socioId = null;
        confermaEl.classList.add('d-none');
        cercaEl.focus();
    });

    // ---- Ospite ----
    document.getElementById('formOspite').addEventListener('submit', function (e) {
        e.preventDefault();
        var nome = document.getElementById('nomeOspite');
        var motivo = document.getElementById('motivoOspite');
        invia({ metodo: 'ospite', nome_ospite: nome.value.trim(), motivo: motivo.value.trim() });
        nome.value = '';
        motivo.value = '';
    });

    // ---- Invio e esito ----
    function invia(payload) {
        fetch(STORE_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
            body: JSON.stringify(payload)
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (typeof data.oggi === 'number') counterEl.textContent = String(data.oggi);
                // Avvisi (certificato medico, modalità ASD): ingresso registrato, esito in giallo
                var avviso = (data.avvisi || []).join(' ');
                if (data.success && !data.duplicata) {
                    if (avviso) {
                        mostra('dup', 'bi-exclamation-triangle-fill', data.nome, 'Ingresso registrato. ' + avviso);
                    } else {
                        mostra('ok', 'bi-check-circle-fill', data.nome, 'Benvenuto! Ingresso registrato.');
                    }
                } else if (data.success) {
                    mostra('dup', 'bi-exclamation-circle-fill', data.nome, 'Ingresso già registrato da pochi minuti.' + (avviso ? ' ' + avviso : ''));
                } else {
                    mostra('err', 'bi-x-circle-fill', 'Non registrato', data.error || 'Errore durante la registrazione.');
                }
            })
            .catch(function () {
                mostra('err', 'bi-wifi-off', 'Errore di rete', 'Verifica la connessione e riprova.');
            });
    }

    function mostra(tipo, iconCls, nameText, msgText) {
        clearTimeout(resetTimer);
        resultEl.textContent = '';
        resultEl.className = 'kiosk-result ' + tipo;

        var icon = document.createElement('i');
        icon.className = 'bi ' + iconCls + ' icon';
        resultEl.appendChild(icon);

        var name = document.createElement('div');
        name.className = 'name';
        name.textContent = nameText || '';
        resultEl.appendChild(name);

        var msg = document.createElement('div');
        msg.className = 'msg';
        msg.textContent = msgText || '';
        resultEl.appendChild(msg);

        resetTimer = setTimeout(function () {
            resultEl.classList.add('d-none');
            scanCooldown = false;
        }, RESET_MS);
    }

    document.getElementById('btnFullscreen').addEventListener('click', function () {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen().catch(function () {});
        } else {
            document.exitFullscreen().catch(function () {});
        }
    });
})();
</script>
@endunless
</body>
</html>
