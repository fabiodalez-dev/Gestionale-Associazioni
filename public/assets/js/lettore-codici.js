/*
 * Campo pronto per i lettori di codici a barre / QR USB (issue #51).
 *
 * Un lettore USB "scrive" il codice come una tastiera velocissima e preme
 * Invio. Il modulo:
 * - tiene il focus sul campo: all'avvio, quando lo perde, alla chiusura di
 *   un overlay (rifocalizza()) e quando la pagina torna visibile; non lo
 *   ruba se l'utente sta usando un altro controllo (campo, select, pulsante,
 *   finestra modale, menu della ricerca per nome);
 * - distingue il lettore dalla tastiera misurando gli intervalli tra i tasti:
 *   sotto ~35 ms in media è un lettore e la lettura parte subito su Invio;
 *   il testo digitato a mano resta in attesa di conferma (pulsante del form
 *   oppure un secondo Invio);
 * - svuota il campo PRIMA della richiesta e accoda le letture: arrivano in
 *   ordine anche se il lettore ne manda una dopo l'altra senza aspettare;
 * - segnala('ok' | 'dup' | 'err') dà il riscontro: bip generato con Web
 *   Audio e classe result-ok / result-dup / result-err sul campo.
 *
 * LettoreCodici.collega(input, {
 *     onCodice: function (codice) { return fetch(...); } // Promise: la coda aspetta
 * });
 * Nessuna dipendenza, compatibile con script-src 'self'.
 */
(function (window, document) {
    'use strict';

    var SOGLIA_MS = 35;
    var MIN_CARATTERI = 3;
    var CLASSI = ['result-ok', 'result-dup', 'result-err'];
    var audio = null;

    function contesto() {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return null;
        if (!audio) {
            try { audio = new Ctx(); } catch (e) { return null; }
        }
        if (audio.state === 'suspended' && audio.resume) audio.resume();
        return audio;
    }

    function bip(frequenza, durataMs, ritardoMs) {
        var ctx = contesto();
        if (!ctx) return;
        var inizio = ctx.currentTime + (ritardoMs || 0) / 1000;
        var osc = ctx.createOscillator();
        var vol = ctx.createGain();
        osc.type = 'square';
        osc.frequency.value = frequenza;
        vol.gain.setValueAtTime(0.08, inizio);
        vol.gain.exponentialRampToValueAtTime(0.0001, inizio + durataMs / 1000);
        osc.connect(vol);
        vol.connect(ctx.destination);
        osc.start(inizio);
        osc.stop(inizio + durataMs / 1000 + 0.02);
    }

    function suona(esito) {
        if (esito === 'ok') {
            bip(1320, 90);
        } else if (esito === 'dup') {
            bip(880, 80);
            bip(880, 80, 140);
        } else {
            bip(220, 400);
        }
    }

    /** Un altro controllo interattivo ha il focus (l'utente lo sta usando). */
    function altroControlloAttivo(input) {
        var el = document.activeElement;
        if (!el || el === input || el === document.body || el === document.documentElement) return false;
        // Un controllo nascosto (schermata cambiata) non è in uso
        if (el.offsetParent === null && getComputedStyle(el).position !== 'fixed') return false;
        if (el.closest && (el.closest('.modal.show') || el.closest('.ricerca-soci-checkin') || el.closest('.dropdown-menu.show'))) return true;
        var tag = (el.tagName || '').toLowerCase();
        return tag === 'input' || tag === 'select' || tag === 'textarea' || tag === 'button' || tag === 'a' || el.isContentEditable;
    }

    function stili() {
        if (document.getElementById('lettore-codici-stili')) return;
        var s = document.createElement('style');
        s.id = 'lettore-codici-stili';
        // Anche con :focus, o vince l'alone azzurro di Bootstrap proprio mentre si usa il campo
        s.textContent = 'input.lettore-in-attesa,input.lettore-in-attesa:focus{outline:3px solid #ffc107;outline-offset:1px}'
            + 'input.result-ok,input.result-ok:focus{box-shadow:0 0 0 .3rem rgba(25,135,84,.55)}'
            + 'input.result-dup,input.result-dup:focus{box-shadow:0 0 0 .3rem rgba(255,193,7,.7)}'
            + 'input.result-err,input.result-err:focus{box-shadow:0 0 0 .3rem rgba(220,53,69,.6)}';
        document.head.appendChild(s);
    }

    function collega(input, opzioni) {
        if (!input || !opzioni || typeof opzioni.onCodice !== 'function') return null;
        stili();

        var tempi = [];
        var coda = [];
        var inCorso = false;
        var inAttesa = false;
        var timerClasse = null;
        var form = input.form || null;
        var avviso = null;

        function attivo() {
            // Il campo è visibile e utilizzabile (pagine con più schermate)
            return !input.disabled && input.offsetParent !== null;
        }

        function rifocalizza() {
            if (!attivo() || altroControlloAttivo(input)) return;
            try { input.focus({ preventScroll: true }); } catch (e) { input.focus(); }
        }

        function mostraAttesa(si) {
            inAttesa = si;
            input.classList.toggle('lettore-in-attesa', si);
            input.setAttribute('data-in-attesa', si ? '1' : '0');
            if (si && !avviso) {
                avviso = document.createElement('div');
                avviso.className = 'form-text lettore-avviso';
                avviso.textContent = 'Premi Invio di nuovo o il pulsante per confermare.';
                var dove = input.closest('.input-group') || input;
                dove.parentNode.insertBefore(avviso, dove.nextSibling);
            }
            if (avviso) avviso.classList.toggle('d-none', !si);
        }

        function prossimo() {
            if (inCorso || !coda.length) return;
            inCorso = true;
            var codice = coda.shift();
            var esito;
            try { esito = opzioni.onCodice(codice); } catch (e) { esito = null; }
            Promise.resolve(esito)
                .catch(function () {})
                .then(function () {
                    inCorso = false;
                    prossimo();
                });
        }

        function invia() {
            var codice = input.value.trim();
            tempi = [];
            mostraAttesa(false);
            // Il campo si svuota subito: la lettura dopo trova il campo pulito
            input.value = '';
            if (!codice) return;
            coda.push(codice);
            prossimo();
        }

        function daLettore() {
            if (tempi.length < MIN_CARATTERI) return false;
            var somma = 0;
            for (var i = 1; i < tempi.length; i++) somma += tempi[i] - tempi[i - 1];
            return somma / (tempi.length - 1) < SOGLIA_MS;
        }

        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (!input.value.trim()) { tempi = []; return; }
                if (daLettore() || inAttesa) {
                    invia();
                } else {
                    mostraAttesa(true);
                }
                return;
            }
            if (e.key && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
                if (input.value === '') tempi = [];
                tempi.push(e.timeStamp || Date.now());
            }
        });
        input.addEventListener('input', function () {
            if (input.value === '') { tempi = []; mostraAttesa(false); }
        });

        // Pulsante del form: conferma il codice digitato a mano
        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                invia();
                rifocalizza();
            });
        }

        input.addEventListener('blur', function () {
            setTimeout(rifocalizza, 0);
        });
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') setTimeout(rifocalizza, 0);
        });
        // Il primo gesto dell'utente sblocca l'audio (policy dei browser)
        document.addEventListener('pointerdown', function () { contesto(); }, { once: true });

        rifocalizza();

        return {
            rifocalizza: rifocalizza,
            segnala: function (esito) {
                suona(esito);
                clearTimeout(timerClasse);
                CLASSI.forEach(function (c) { input.classList.remove(c); });
                input.classList.add('result-' + esito);
                timerClasse = setTimeout(function () { input.classList.remove('result-' + esito); }, 1200);
            },
            inCoda: function () { return coda.length + (inCorso ? 1 : 0); }
        };
    }

    window.LettoreCodici = { collega: collega, suona: suona };
})(window, document);
