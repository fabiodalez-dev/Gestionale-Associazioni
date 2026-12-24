// Indirizzi: città, provincia e CAP dal dataset dei comuni italiani (issue #60).
// Campi agganciati con data-indirizzo="cap|citta|provincia" e l'URL base degli
// endpoint in data-indirizzi-url (sul campo o su un contenitore). I campi del
// gruppo sono quelli dentro lo stesso [data-indirizzo-gruppo] o lo stesso form.
// Si compilano solo i campi vuoti o compilati in precedenza da qui: quello che
// l'utente scrive non viene mai sovrascritto.
(function () {
    'use strict';

    var gruppi = [];
    document.querySelectorAll('[data-indirizzo]').forEach(function (campo) {
        var radice = campo.closest('[data-indirizzo-gruppo]') || campo.form || document.body;
        var gruppo = gruppi.filter(function (g) { return g.radice === radice; })[0];
        if (!gruppo) { gruppo = { radice: radice }; gruppi.push(gruppo); }
        gruppo[campo.dataset.indirizzo] = campo;
        var host = campo.closest('[data-indirizzi-url]');
        if (host) gruppo.url = host.dataset.indirizziUrl.replace(/\/$/, '');
    });

    var contatore = 0;

    function scrivi(campo, valore) {
        if (!campo || !valore) return;
        if (campo.value.trim() !== '' && campo.dataset.indirizzoAuto !== '1') return;
        campo.value = valore;
        campo.dataset.indirizzoAuto = '1';
        campo.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function json(url) {
        return fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : { comuni: [] }; })
            .catch(function () { return { comuni: [] }; });
    }

    function datalist(campo) {
        if (!campo.list) {
            var dl = document.createElement('datalist');
            dl.id = 'indirizzo-comuni-' + (++contatore);
            campo.parentNode.appendChild(dl);
            campo.setAttribute('list', dl.id);
            campo.setAttribute('autocomplete', 'off');
        }
        return campo.list;
    }

    function opzioni(campo, comuni) {
        var dl = datalist(campo);
        dl.textContent = '';
        comuni.forEach(function (c) {
            var o = document.createElement('option');
            o.value = c.nome;
            if (c.sigla) o.label = c.nome + ' (' + c.sigla + ')';
            dl.appendChild(o);
        });
    }

    gruppi.forEach(function (g) {
        if (!g.url) return;
        var ultimiComuni = [];
        var timer = null;
        var timerCap = null;

        // Una ricerca partita insieme all'invio riscriverebbe la sessione e
        // farebbe sparire il messaggio di conferma o gli errori del modulo
        var inviato = false;
        var modulo = (g.citta || g.cap || g.provincia).form;
        if (modulo) modulo.addEventListener('submit', function (e) {
            if (e.defaultPrevented) return;
            clearTimeout(timer);
            clearTimeout(timerCap);
            inviato = true;
        });
        // Tornando indietro la pagina riparte com'era
        window.addEventListener('pageshow', function () { inviato = false; });

        // L'utente che scrive in un campo se ne riprende il controllo
        ['cap', 'citta', 'provincia'].forEach(function (k) {
            if (g[k]) g[k].addEventListener('input', function (e) { if (e.isTrusted) delete g[k].dataset.indirizzoAuto; });
        });

        if (g.cap) {
            var richiestaCap = 0;
            g.cap.addEventListener('change', function () {
                var cap = g.cap.value.trim();
                var richiesta = ++richiestaCap;
                // I suggerimenti del CAP precedente non valgono più
                ultimiComuni = [];
                if (g.citta && g.citta.list) g.citta.list.textContent = '';
                clearTimeout(timerCap);
                if (inviato || !/^\d{5}$/.test(cap)) return;
                // Con Invio il campo cambia un attimo prima dell'invio del modulo: si aspetta anche qui
                timerCap = setTimeout(function () {
                    json(g.url + '/cap/' + encodeURIComponent(cap)).then(function (d) {
                        // Risposta superata da un CAP scritto dopo
                        if (richiesta !== richiestaCap || g.cap.value.trim() !== cap) return;
                        var comuni = d.comuni || [];
                        if (comuni.length === 1) {
                            scrivi(g.citta, comuni[0].nome);
                            scrivi(g.provincia, comuni[0].sigla);
                        } else if (comuni.length > 1 && g.citta) {
                            ultimiComuni = comuni.map(function (c) { return { nome: c.nome, sigla: c.sigla, cap: c.cap_unico ? [cap] : [] }; });
                            opzioni(g.citta, ultimiComuni);
                        }
                    });
                }, 250);
            });
        }

        if (g.citta) {
            g.citta.addEventListener('input', function () {
                clearTimeout(timer);
                var q = g.citta.value.trim();
                if (q.length < 2) return;
                timer = setTimeout(function () {
                    json(g.url + '/comuni?' + new URLSearchParams({ q: q }).toString()).then(function (d) {
                        ultimiComuni = d.comuni || [];
                        opzioni(g.citta, ultimiComuni);
                    });
                }, 250);
            });
            g.citta.addEventListener('change', function () {
                var nome = g.citta.value.trim().toLowerCase();
                var scelto = ultimiComuni.filter(function (c) { return c.nome.toLowerCase() === nome; });
                if (scelto.length !== 1) return;
                scrivi(g.provincia, scelto[0].sigla);
                if (scelto[0].cap && scelto[0].cap.length === 1) scrivi(g.cap, scelto[0].cap[0]);
            });
        }
    });
})();
