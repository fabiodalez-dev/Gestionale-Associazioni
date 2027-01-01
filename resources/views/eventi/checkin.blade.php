{{-- Pagina mobile standalone di check-in evento: nessuna sessione, parla solo con l'API REST v1 (Bearer API key). --}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Check-in Evento</title>
    <meta name="theme-color" content="#0D9488">
    <link rel="apple-touch-icon" href="{{ asset('assets/icons/icon-192.png') }}">
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <style>
        :root { --brand: #0D9488; }
        body { background: #f5f5f5; min-height: 100vh; min-height: 100dvh; }
        .checkin-header { background: var(--brand); color: #fff; padding: 12px 16px; position: sticky; top: 0; z-index: 100; }
        .checkin-header h1 { font-size: 1.1rem; margin: 0; }
        .counter { font-size: 1.3rem; font-weight: 700; }
        .counter .num { font-size: 2rem; }

        /* Setup screen */
        .setup-card { max-width: 440px; margin: 60px auto; }

        /* Event selection */
        .event-card { cursor: pointer; transition: transform .15s, box-shadow .15s; }
        .event-card:hover, .event-card:focus { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,.15); }
        .event-card.today { border-left: 4px solid var(--brand); }

        /* Scanner area */
        #qr-reader { width: 100%; max-width: 400px; margin: 0 auto; border-radius: 12px; overflow: hidden; }
        #qr-reader video { border-radius: 12px; }

        /* Result overlay */
        .result-overlay {
            position: fixed; inset: 0; z-index: 9999;
            display: flex; align-items: center; justify-content: center;
            animation: fadeIn .2s ease;
        }
        .result-overlay .result-card {
            text-align: center; padding: 40px 32px; border-radius: 20px;
            color: #fff; min-width: 280px; max-width: 90vw;
            box-shadow: 0 8px 32px rgba(0,0,0,.3);
        }
        .result-overlay .result-card .icon { font-size: 3.5rem; }
        .result-overlay .result-card .name { font-size: 1.5rem; font-weight: 700; margin-top: 12px; }
        .result-overlay .result-card .msg { font-size: 1rem; margin-top: 8px; opacity: .9; }
        .result-ok { background: rgba(25,135,84,.97); }
        .result-dup { background: rgba(255,193,7,.97); color: #333 !important; }
        .result-dup .msg { color: #333 !important; }
        .result-err { background: rgba(220,53,69,.97); }
        .result-coda { background: rgba(13,71,161,.97); }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }

        /* Recent list */
        .recent-item { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid #eee; }
        .recent-item .ri-icon { font-size: 1.2rem; }
        .recent-item .ri-name { flex: 1; font-weight: 500; }
        .recent-item .ri-time { color: #888; font-size: .85rem; }
    </style>
    @include('partials.contorno-tastiera')
    @include('partials.pwa')
</head>
<body>

<!-- Letture fatte senza rete: quante aspettano e quali non sono state accettate -->
<div id="stato-coda" class="alert alert-info rounded-0 mb-0 py-2 d-none">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <span id="testo-coda" class="flex-grow-1" role="status"></span>
        <button type="button" class="btn btn-sm btn-primary" id="btnSincronizza">Invia ora</button>
    </div>
    <div id="letture-respinte" class="mt-2 d-none">
        <strong>Non accettate</strong>
        <ul id="elenco-respinte" class="mb-2 small"></ul>
        <button type="button" class="btn btn-sm btn-outline-primary" id="btnRespinteViste">Ho visto, togli l'elenco</button>
    </div>
</div>

<!-- ============ SCHERMATA: Setup (API Key) ============ -->
<div id="screen-setup">
    <div class="setup-card card shadow-sm">
        <div class="card-body p-4">
            <div class="text-center mb-4">
                <i class="bi bi-qr-code-scan" style="font-size:3rem;color:var(--brand)"></i>
                <h2 class="mt-2">Check-in Evento</h2>
                <p class="text-muted">Inserisci la chiave API per iniziare</p>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold" for="apiKeyInput">Chiave API</label>
                <input type="password" id="apiKeyInput" class="form-control form-control-lg" placeholder="sk_...">
            </div>
            <div id="setup-error" class="alert alert-danger d-none"></div>
            <button id="btnSetup" class="btn btn-lg w-100" style="background:var(--brand);color:#fff">
                <i class="bi bi-arrow-right-circle me-1"></i> Connetti
            </button>
            <button type="button" id="btnSenzaRete" class="btn btn-outline-secondary w-100 mt-2 d-none"></button>
        </div>
    </div>
</div>

<!-- ============ SCHERMATA: Selezione evento ============ -->
<div id="screen-events" class="d-none">
    <div class="checkin-header d-flex justify-content-between align-items-center">
        <h1><i class="bi bi-calendar-event me-2"></i>Seleziona Evento</h1>
        <button class="btn btn-sm btn-outline-light" id="btnLogout" title="Esci" aria-label="Esci"><i class="bi bi-box-arrow-left"></i></button>
    </div>
    <div class="container py-3">
        <div id="events-list" class="row g-3"></div>
        <div id="events-empty" class="text-center py-5 d-none">
            <i class="bi bi-calendar-x" style="font-size:3rem;color:#ccc"></i>
            <p class="text-muted mt-2">Nessun evento trovato.</p>
        </div>
    </div>
</div>

<!-- ============ SCHERMATA: Scanner check-in ============ -->
<div id="screen-checkin" class="d-none">
    <div class="checkin-header">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h1 id="checkin-event-name">Evento</h1>
            </div>
            <button class="btn btn-sm btn-outline-light" id="btnChangeEvent"><i class="bi bi-arrow-left me-1"></i>Cambia</button>
        </div>
        <div class="counter mt-1">
            <i class="bi bi-people-fill me-1"></i>
            <span class="num" id="checkin-counter">0</span> ingressi registrati
        </div>
    </div>

    <div class="container py-3">
        <!-- Scanner QR -->
        <div id="qr-reader" class="mb-3"></div>

        <!-- Inserimento manuale -->
        <form id="manualForm" class="d-flex gap-2 mb-4" style="max-width:400px;margin:0 auto">
            <input type="text" id="manualInput" class="form-control" placeholder="Tessera, socio o biglietto PRN-…" aria-label="Numero di tessera, di socio o codice del biglietto">
            <button type="submit" class="btn" style="background:var(--brand);color:#fff;white-space:nowrap"><i class="bi bi-check-lg"></i> OK</button>
        </form>

        <!-- Ultimi check-in -->
        <div style="max-width:400px;margin:0 auto">
            <h6 class="text-muted"><i class="bi bi-clock-history me-1"></i>Ultimi check-in</h6>
            <div id="recent-list"></div>
        </div>
    </div>
</div>

<!-- Overlay esito (mostrato dinamicamente) -->
<div id="result-overlay" class="result-overlay d-none" role="alert"></div>

{{-- html5-qrcode servito come asset locale (CSP irrigidita: nessun CDN esterno) --}}
<script src="{{ asset('assets/vendor/html5-qrcode/html5-qrcode.min.js') }}"></script>
<script src="{{ asset('assets/js/lettore-codici.js') }}"></script>
<script src="{{ asset('assets/js/coda-checkin.js') }}"></script>
<script @cspNonce>
(function() {
    'use strict';

    var API_BASE = @json($apiBaseUrl);

    // Stato. La chiave API vive in sessionStorage (mai nello storage persistente):
    // sparisce alla chiusura della scheda e non resta su un dispositivo condiviso.
    var apiKey = sessionStorage.getItem('checkin_api_key') || '';
    var currentEventId = null;
    var currentEventName = '';
    var checkinCount = 0;
    var recentItems = [];
    var scanner = null;
    var scanCooldown = false;

    var invioInCorso = false;
    var chiaveRifiutata = false;
    var riprova = null;

    // Riferimenti DOM
    var statoCoda = document.getElementById('stato-coda');
    var testoCoda = document.getElementById('testo-coda');
    var btnSenzaRete = document.getElementById('btnSenzaRete');
    var screenSetup = document.getElementById('screen-setup');
    var screenEvents = document.getElementById('screen-events');
    var screenCheckin = document.getElementById('screen-checkin');
    var apiKeyInput = document.getElementById('apiKeyInput');
    var setupError = document.getElementById('setup-error');
    var eventsList = document.getElementById('events-list');
    var eventsEmpty = document.getElementById('events-empty');
    var checkinEventName = document.getElementById('checkin-event-name');
    var checkinCounter = document.getElementById('checkin-counter');
    var manualInput = document.getElementById('manualInput');
    var recentListEl = document.getElementById('recent-list');
    var overlay = document.getElementById('result-overlay');

    // ---- Helper ----
    function apiFetch(path, options) {
        options = options || {};
        options.headers = Object.assign({
            'Authorization': 'Bearer ' + apiKey,
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        }, options.headers || {});
        return fetch(API_BASE + path, options);
    }

    function showScreen(name) {
        screenSetup.classList.toggle('d-none', name !== 'setup');
        screenEvents.classList.toggle('d-none', name !== 'events');
        screenCheckin.classList.toggle('d-none', name !== 'checkin');
        if (name !== 'checkin' && scanner) {
            fermaScanner(scanner);
            scanner = null;
        }
    }

    // Senza fotocamera, o mentre si aspetta il permesso, stop() lancia un errore invece di restituirlo
    function fermaScanner(quale) {
        try { quale.stop().catch(function() {}); } catch (e) { /* non era partita */ }
    }

    // ---- Setup ----
    document.getElementById('btnSetup').addEventListener('click', doSetup);
    apiKeyInput.addEventListener('keydown', function(e) { if (e.key === 'Enter') doSetup(); });

    function doSetup() {
        var key = apiKeyInput.value.trim();
        if (!key) return;
        setupError.classList.add('d-none');

        provaChiave(key)
            .then(function(data) {
                if (data.success) {
                    apiKey = key;
                    sessionStorage.setItem('checkin_api_key', key);
                    chiaveRifiutata = false;
                    loadEvents();
                    sincronizza();
                } else {
                    showSetupError(data.error || 'Chiave API non valida.');
                }
            })
            .catch(function() {
                showSetupError('Errore di connessione. Verifica la chiave API.');
                proponiSenzaRete();
            });
    }

    // Con poco segnale la richiesta può restare appesa: anche qui ci si arrende
    function provaChiave(key) {
        return conLimite('/', { headers: { 'Authorization': 'Bearer ' + key } });
    }

    function showSetupError(msg) {
        setupError.textContent = msg;
        setupError.classList.remove('d-none');
    }

    // Auto-connessione se la chiave è salvata
    if (apiKey) {
        provaChiave(apiKey).then(function(d) {
            if (d.success) { loadEvents(); sincronizza(); }
            else { showScreen('setup'); }
        }).catch(function() { apriSenzaRete(); });
    } else {
        showScreen('setup');
        if (!navigator.onLine) proponiSenzaRete();
    }

    // Senza rete la chiave non si può controllare: si legge per l'ultimo
    // evento scelto, e la chiave serve di nuovo solo per inviare
    function apriSenzaRete() {
        var evento = CodaCheckin.evento();
        if (evento) { selectEvent(evento); } else { showScreen('setup'); }
        // Se la rete c'è ma è debole l'evento «online» non arriva: la coda riparte da qui
        sincronizza();
    }

    function proponiSenzaRete() {
        var evento = CodaCheckin.evento();
        btnSenzaRete.classList.toggle('d-none', !evento);
        if (evento) btnSenzaRete.textContent = 'Continua senza rete: ' + evento.titolo;
    }
    btnSenzaRete.addEventListener('click', apriSenzaRete);

    // ---- Logout ----
    document.getElementById('btnLogout').addEventListener('click', function() {
        var inAttesa = CodaCheckin.elenco().length;
        if (inAttesa && !confirm((inAttesa === 1 ? 'C\'è una lettura non ancora inviata' : 'Ci sono ' + inAttesa + ' letture non ancora inviate')
            + ': se esci si perde tutto. Uscire lo stesso?')) return;
        CodaCheckin.svuota();
        aggiornaCoda();
        btnSenzaRete.classList.add('d-none');
        apiKey = '';
        apiKeyInput.value = '';
        showScreen('setup');
    });

    // ---- Eventi ----
    function loadEvents() {
        showScreen('events');
        // Con poco segnale una richiesta può restare appesa: dopo un po' si dice che manca la rete
        (navigator.onLine ? conLimite('/eventi?limit=100') : Promise.reject(new Error('senza rete')))
            .then(function(data) {
                if (!data.success || !data.eventi || data.eventi.length === 0) {
                    eventsList.textContent = '';
                    eventsEmpty.classList.remove('d-none');
                    return;
                }
                eventsEmpty.classList.add('d-none');
                var today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Rome' });

                // Card costruite con metodi DOM sicuri (anti-XSS: mai innerHTML con dati API)
                eventsList.textContent = '';
                data.eventi.forEach(function(ev) {
                    var evDate = (ev.data_evento || '').slice(0, 10);
                    var isToday = evDate === today;

                    var col = document.createElement('div');
                    col.className = 'col-sm-6 col-lg-4';

                    // Un pulsante vero: si sceglie anche con Invio e Spazio, e dentro ammette solo <span>
                    var card = document.createElement('button');
                    card.type = 'button';
                    card.className = 'card event-card w-100 text-start' + (isToday ? ' today' : '');
                    card.dataset.id = ev.id;
                    card.dataset.name = ev.titolo;

                    var body = document.createElement('span');
                    body.className = 'card-body d-block w-100';

                    var title = document.createElement('span');
                    title.className = 'card-title h5 d-block';
                    title.textContent = ev.titolo;
                    body.appendChild(title);

                    var dateLine = document.createElement('span');
                    dateLine.className = 'card-text d-block text-muted mb-1';
                    dateLine.innerHTML = '<i class="bi bi-calendar me-1"></i>';
                    dateLine.appendChild(document.createTextNode(formatDateTime(ev.data_evento)));
                    body.appendChild(dateLine);

                    if (ev.luogo) {
                        var locLine = document.createElement('span');
                        locLine.className = 'card-text d-block text-muted mb-0';
                        locLine.innerHTML = '<i class="bi bi-geo-alt me-1"></i>';
                        locLine.appendChild(document.createTextNode(ev.luogo));
                        body.appendChild(locLine);
                    }

                    if (isToday) {
                        var badge = document.createElement('span');
                        badge.className = 'badge bg-warning text-dark mt-2';
                        badge.textContent = 'Oggi';
                        body.appendChild(badge);
                    }

                    card.appendChild(body);
                    col.appendChild(card);
                    eventsList.appendChild(col);

                    card.addEventListener('click', function() {
                        selectEvent(ev);
                    });
                });
            })
            .catch(function() {
                eventsList.textContent = '';
                var alert = document.createElement('div');
                alert.className = 'col-12';
                var inner = document.createElement('div');
                inner.className = 'alert alert-danger';
                inner.textContent = 'L\'elenco degli eventi non si carica: forse manca la rete.';
                alert.appendChild(inner);
                eventsEmpty.classList.add('d-none');
                eventsList.appendChild(alert);
                // Si resta qui, dove c'è «Esci»: allo scanner si torna con il pulsante
                var evento = CodaCheckin.evento();
                if (!evento) return;
                var torna = document.createElement('button');
                torna.type = 'button';
                torna.id = 'btnTornaScanner';
                torna.className = 'btn btn-primary';
                torna.textContent = 'Continua senza rete: ' + evento.titolo;
                torna.addEventListener('click', apriSenzaRete);
                alert.appendChild(torna);
            });
    }

    function formatDateTime(dt) {
        if (!dt) return '';
        var d = new Date(dt.replace(' ', 'T'));
        if (isNaN(d.getTime())) return dt;
        var dd = String(d.getDate()).padStart(2, '0');
        var mm = String(d.getMonth() + 1).padStart(2, '0');
        var hh = String(d.getHours()).padStart(2, '0');
        var mi = String(d.getMinutes()).padStart(2, '0');
        return dd + '/' + mm + '/' + d.getFullYear() + ' ' + hh + ':' + mi;
    }

    // ---- Selezione evento ----
    function selectEvent(evento) {
        var id = evento.id;
        var name = evento.titolo;
        CodaCheckin.evento(evento);
        currentEventId = id;
        currentEventName = name;
        checkinCount = parseInt(sessionStorage.getItem('checkin_count_' + id) || '0', 10);
        recentItems = JSON.parse(sessionStorage.getItem('checkin_recent_' + id) || '[]');
        checkinEventName.textContent = name;
        checkinCounter.textContent = checkinCount;
        renderRecent();
        showScreen('checkin');
        startScanner();
        lettore.rifocalizza();
    }

    document.getElementById('btnChangeEvent').addEventListener('click', function() {
        currentEventId = null;
        loadEvents();
    });

    // ---- Scanner QR ----
    function startScanner() {
        if (scanner) return;
        var questo = scanner = new Html5Qrcode('qr-reader');
        questo.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 250, height: 250 } },
            onQrScanned,
            function() {} // ignora gli errori di scansione
        ).then(function() {
            // Permesso dato quando si era già usciti dallo scanner
            if (scanner !== questo) fermaScanner(questo);
        }).catch(function() {
            var el = document.getElementById('qr-reader');
            el.textContent = '';
            var warn = document.createElement('div');
            warn.className = 'alert alert-warning m-3';
            warn.innerHTML = '<i class="bi bi-camera-video-off me-1"></i>';
            warn.appendChild(document.createTextNode('Fotocamera non disponibile. Usa l\'inserimento manuale.'));
            el.appendChild(warn);
        });
    }

    function onQrScanned(text) {
        if (scanCooldown) return;
        scanCooldown = true;
        setTimeout(function() { scanCooldown = false; }, 2000);

        doCheckin(text);
    }

    // ---- Inserimento manuale e lettori USB (issue #51) ----
    // LettoreCodici svuota il campo prima della richiesta, accoda le letture
    // e tiene il focus; il testo digitato a mano aspetta la conferma.
    var lettore = LettoreCodici.collega(manualInput, {
        onCodice: doCheckin
    });

    // ---- Chiamata API check-in ----
    // Il testo letto parte così com'è: tessere e biglietti li riconosce il server
    function doCheckin(codice) {
        // Presi adesso: la risposta può arrivare quando si è già cambiato evento
        var evento = currentEventId;
        var titolo = currentEventName;
        // Senza chiave non si può inviare: la lettura aspetta in coda
        if (!navigator.onLine || !apiKey) return Promise.resolve(accoda(evento, titolo, codice, ''));

        return invia(evento, { codice: codice })
        .then(function(risposta) {
            var data = risposta.dati;
            if (CodaCheckin.daRitentare(risposta.stato, data)) {
                if (risposta.stato === 401 || risposta.stato === 403) chiaveRifiutata = true;
                accoda(evento, titolo, codice, data && data.error ? data.error : '');
                return;
            }
            if (data.success) {
                var biglietto = data.biglietto;
                var nome = data.socio ? data.socio.cognome + ' ' + data.socio.nome
                    : (biglietto ? [biglietto.account_cognome, biglietto.account_nome].filter(Boolean).join(' ') || biglietto.codice : '');
                // Del biglietto si legge il messaggio: quanti posti entrano e quanti restano
                var esito = biglietto ? data.message : '';
                // Avvisi (certificato medico, modalità ASD): check-in registrato, esito in giallo
                var avviso = (data.avvisi || []).join(' ');
                if (data.already_checked_in) {
                    showResult('dup', nome, (esito || 'Già registrato.') + (avviso ? ' ' + avviso : ''));
                    addRecent(nome, 'dup');
                } else {
                    conta(evento, data);
                    // In giallo anche il biglietto con un posto rimasto fuori
                    var attenzione = avviso || data.posti_da_verificare;
                    showResult(attenzione ? 'dup' : 'ok', nome, (esito || 'Check-in OK.') + (avviso ? ' ' + avviso : ''));
                    addRecent(nome, attenzione ? 'dup' : 'ok');
                }
            } else {
                showResult('err', '', data.error || 'Errore sconosciuto');
            }
        })
        .catch(function() {
            accoda(evento, titolo, codice, '');
        });
    }

    /** Fallisce solo se il server non risponde: una pagina che non è dell'API (Wi-Fi con login) torna senza dati. */
    function invia(evento, corpo) {
        return conLimite('/eventi/' + encodeURIComponent(evento) + '/checkin', { method: 'POST', body: JSON.stringify(corpo) }, function(r) {
            return r.json().catch(function() { return null; }).then(function(dati) {
                return { stato: r.status, dati: dati, attesa: parseInt(r.headers.get('Retry-After') || '0', 10) };
            });
        });
    }

    /** Richiesta all'API che si arrende dopo 15 secondi, lettura della risposta compresa. */
    function conLimite(percorso, opzioni, leggi) {
        var stop = window.AbortController ? new AbortController() : null;
        var tempo = setTimeout(function() { if (stop) stop.abort(); }, 15000);
        opzioni = opzioni || {};
        if (stop) opzioni.signal = stop.signal;
        return apiFetch(percorso, opzioni).then(leggi || function(r) { return r.json(); }).finally(function() { clearTimeout(tempo); });
    }

    function conta(evento, data) {
        var totale = parseInt(sessionStorage.getItem('checkin_count_' + evento) || '0', 10) + (data.biglietto ? data.posti_registrati : 1);
        sessionStorage.setItem('checkin_count_' + evento, String(totale));
        if (evento === currentEventId) {
            checkinCount = totale;
            checkinCounter.textContent = totale;
        }
    }

    // ---- Letture senza rete (coda-checkin.js) ----
    function accoda(evento, titolo, codice, motivo) {
        var esito = CodaCheckin.aggiungi(evento, titolo, codice);
        if (esito === 'piena') {
            showResult('err', '', 'Non salvata: il telefono non ha spazio per le letture. Segnala il nome a mano.');
            return;
        }
        showResult('coda', esito === 'ripetuta' ? 'Già in attesa' : 'Salvata, non verificata',
            (motivo ? motivo + ' ' : '') + 'Il controllo si fa all\'invio (' + CodaCheckin.elenco().length + ' in attesa).');
        if (esito === 'salvata') addRecent('Da verificare', 'coda');
        aggiornaCoda();
        // La rete c'è ma il server non ha risposto: si riprova da soli
        clearTimeout(riprova);
        if (navigator.onLine) riprova = setTimeout(sincronizza, 30000);
    }

    function aggiornaCoda(nota) {
        var n = CodaCheckin.elenco().length;
        var respinte = CodaCheckin.respinte();
        var senzaRete = !navigator.onLine;
        var testo = n === 0 ? '' : (n === 1 ? '1 lettura da inviare' : n + ' letture da inviare');
        if (senzaRete) testo = 'Senza rete' + (testo ? ' · ' + testo : ': le letture restano su questo telefono');
        if (n && !senzaRete && (chiaveRifiutata || !apiKey)) testo += ' · serve una chiave valida';
        testoCoda.textContent = [testo, nota].filter(Boolean).join(' · ');
        statoCoda.classList.toggle('d-none', !testoCoda.textContent && !respinte.length);
        document.getElementById('btnSincronizza').classList.toggle('d-none', n === 0 || senzaRete);

        document.getElementById('letture-respinte').classList.toggle('d-none', !respinte.length);
        var lista = document.getElementById('elenco-respinte');
        lista.textContent = '';
        respinte.forEach(function(r) {
            var li = document.createElement('li');
            li.textContent = r.codice + ', ' + formatDateTime(r.letto_il) + ', ' + r.titolo + ': ' + r.motivo;
            lista.appendChild(li);
        });
    }

    function sincronizza() {
        clearTimeout(riprova);
        if (invioInCorso || !navigator.onLine || !CodaCheckin.elenco().length) { aggiornaCoda(); return; }
        if (!apiKey || chiaveRifiutata) { aggiornaCoda(); return; }
        invioInCorso = true;
        aggiornaCoda('Invio in corso…');
        CodaCheckin.sincronizza(function(riga) {
            return invia(riga.evento, { codice: riga.codice, letto_il: riga.letto_il });
        }, function(riga, dati) {
            if (!dati.already_checked_in) conta(riga.evento, dati);
        }).then(function(esito) {
            invioInCorso = false;
            if (esito.fermata === 'chiave') chiaveRifiutata = true;
            else if (esito.fermata) riprova = setTimeout(sincronizza, Math.max(esito.attesa, 30) * 1000);
            aggiornaCoda(esito.inviate || esito.respinte
                ? 'Inviate ' + esito.inviate + (esito.respinte ? ', non accettate ' + esito.respinte : '') : '');
        });
    }

    document.getElementById('btnSincronizza').addEventListener('click', function() {
        // Senza una chiave buona la si chiede: poi l'invio riparte da solo
        if (!apiKey || chiaveRifiutata) { currentEventId = null; showScreen('setup'); showSetupError('Inserisci la chiave API per inviare le letture.'); return; }
        sincronizza();
    });
    document.getElementById('btnRespinteViste').addEventListener('click', function() {
        CodaCheckin.dimenticaRespinte();
        aggiornaCoda();
    });
    window.addEventListener('online', sincronizza);
    window.addEventListener('offline', function() { aggiornaCoda(); });
    aggiornaCoda();

    // La pagina, senza dati personali, resta disponibile senza rete. Un service
    // worker aggiornato cancella la cache del precedente: si chiede di nuovo
    if ('serviceWorker' in navigator) {
        var conserva = function() {
            navigator.serviceWorker.ready.then(function(r) { if (r.active) r.active.postMessage('conserva-checkin'); });
        };
        conserva();
        navigator.serviceWorker.addEventListener('controllerchange', conserva);
    }

    // ---- Overlay esito (costruito via DOM per sicurezza XSS) ----
    function showResult(type, name, msg) {
        var cls = type === 'ok' ? 'result-ok' : (type === 'dup' ? 'result-dup' : (type === 'coda' ? 'result-coda' : 'result-err'));
        var icon = type === 'ok' ? 'bi-check-circle-fill' : (type === 'dup' ? 'bi-exclamation-triangle-fill' : (type === 'coda' ? 'bi-cloud-slash' : 'bi-x-circle-fill'));
        lettore.segnala(type === 'coda' ? 'dup' : (type === 'ok' || type === 'dup' ? type : 'err'));

        overlay.textContent = '';
        var card = document.createElement('div');
        card.className = 'result-card ' + cls;

        var iconDiv = document.createElement('div');
        iconDiv.className = 'icon';
        var iconEl = document.createElement('i');
        iconEl.className = 'bi ' + icon;
        iconDiv.appendChild(iconEl);
        card.appendChild(iconDiv);

        if (name) {
            var nameDiv = document.createElement('div');
            nameDiv.className = 'name';
            nameDiv.textContent = name;
            card.appendChild(nameDiv);
        }

        var msgDiv = document.createElement('div');
        msgDiv.className = 'msg';
        msgDiv.textContent = msg;
        card.appendChild(msgDiv);

        overlay.appendChild(card);
        overlay.classList.remove('d-none');

        var timer = setTimeout(dismissOverlay, 3000);
        overlay.addEventListener('click', function handler() {
            clearTimeout(timer);
            overlay.removeEventListener('click', handler);
            dismissOverlay();
        });
    }

    function dismissOverlay() {
        overlay.classList.add('d-none');
        lettore.rifocalizza();
    }

    // ---- Lista recenti (costruita via DOM per sicurezza XSS) ----
    function addRecent(name, type) {
        var now = new Date();
        var time = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
        recentItems.unshift({ name: name, type: type, time: time });
        if (recentItems.length > 10) recentItems.length = 10;
        sessionStorage.setItem('checkin_recent_' + currentEventId, JSON.stringify(recentItems));
        renderRecent();
    }

    function renderRecent() {
        recentListEl.textContent = '';
        if (!recentItems.length) {
            var p = document.createElement('p');
            p.className = 'text-muted';
            p.textContent = 'Nessun check-in ancora.';
            recentListEl.appendChild(p);
            return;
        }
        recentItems.forEach(function(item) {
            var row = document.createElement('div');
            row.className = 'recent-item';

            var iconSpan = document.createElement('span');
            iconSpan.className = 'ri-icon';
            var iconI = document.createElement('i');
            iconI.className = 'bi ' + (item.type === 'ok' ? 'bi-check-circle-fill text-success' : (item.type === 'coda' ? 'bi-cloud-slash text-primary' : 'bi-exclamation-triangle-fill text-warning'));
            iconSpan.appendChild(iconI);

            var nameSpan = document.createElement('span');
            nameSpan.className = 'ri-name';
            nameSpan.textContent = item.name;

            var timeSpan = document.createElement('span');
            timeSpan.className = 'ri-time';
            timeSpan.textContent = item.time;

            row.appendChild(iconSpan);
            row.appendChild(nameSpan);
            row.appendChild(timeSpan);
            recentListEl.appendChild(row);
        });
    }

})();
</script>
</body>
</html>
