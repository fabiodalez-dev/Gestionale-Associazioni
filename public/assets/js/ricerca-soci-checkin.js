/*
 * Ricerca del socio per nome nei check-in (issue #50): menu a tendina sotto
 * il campo del codice, per chi ha dimenticato la tessera o ha il QR illeggibile.
 *
 * RicercaSociCheckin.collega(input, {
 *     url: '/tessere/checkin/cerca',      // endpoint JSON ?q= → { risultati: [...] }
 *     onScelta: function (socio) { ... }  // socio confermato con il pulsante
 * });
 *
 * - la ricerca parte da 3 caratteri, con un debounce;
 * - il testo che ha la forma di un codice (UUID, URL, PRN-, hash di 64
 *   esadecimali) non avvia la ricerca: è un lettore di codici a barre o un
 *   codice digitato, e Invio senza selezione funziona come sempre;
 * - i suggerimenti sono pulsanti veri: ci si arriva con Tab o con la freccia
 *   giù, si scorrono con le frecce, Esc torna al campo. Il focus si sposta
 *   davvero, così Invio nel campo resta sempre quello del lettore di codici;
 * - il socio scelto va confermato con un pulsante, per non registrare la
 *   persona sbagliata con un tocco distratto.
 * Nessuna dipendenza, compatibile con script-src 'self'.
 */
(function (window, document) {
    'use strict';

    var MIN = 3;
    var ATTESA_MS = 250;

    function sembraUnCodice(testo) {
        return /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(testo)
            || /^https?:\/\//i.test(testo)
            || /^PRN-/i.test(testo)
            || /^[a-f0-9]{64}$/i.test(testo);
    }

    /** Frecce ed Esc fra il campo e i pulsanti della lista. */
    function frecce(input, lista, chiudi) {
        function voci() { return Array.prototype.slice.call(lista.querySelectorAll('button')); }
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' && voci().length) {
                e.preventDefault();
                voci()[0].focus();
            }
        });
        lista.addEventListener('keydown', function (e) {
            var tutte = voci();
            var qui = tutte.indexOf(document.activeElement);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                // Sopra la prima c'è il campo, sotto l'ultima ci si ferma
                var dove = qui + (e.key === 'ArrowDown' ? 1 : -1);
                (dove < 0 ? input : tutte[Math.min(dove, tutte.length - 1)]).focus();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                input.focus();
                chiudi();
            }
        });
    }

    function quanti(n) {
        return n === 0 ? 'Nessun socio trovato.' : n === 1 ? '1 socio trovato.' : n + ' soci trovati.';
    }

    function collega(input, opzioni) {
        if (!input || !opzioni || !opzioni.url) return null;

        var box = document.createElement('div');
        box.className = 'ricerca-soci-checkin position-relative';
        box.style.zIndex = '20';
        var lista = document.createElement('div');
        lista.className = 'list-group shadow-sm position-absolute w-100 d-none';
        lista.setAttribute('role', 'group');
        lista.setAttribute('aria-label', 'Soci trovati');
        // Già nella pagina prima della ricerca, altrimenti i lettori di schermo non lo leggono
        var stato = document.createElement('div');
        stato.className = 'visually-hidden';
        stato.setAttribute('role', 'status');
        var conferma = document.createElement('div');
        conferma.className = 'alert alert-light border mt-2 mb-0 d-none text-dark';
        box.appendChild(stato);
        box.appendChild(lista);
        box.appendChild(conferma);
        var ancora = opzioni.dopo || input.closest('form') || input;
        ancora.parentNode.insertBefore(box, ancora.nextSibling);

        var timer = null;
        var ultimaRichiesta = 0;

        // Una risposta in arrivo non deve rifare la lista mentre ci si è dentro, né riaprirla
        function interrompi() {
            clearTimeout(timer);
            ultimaRichiesta++;
        }
        lista.addEventListener('focusin', interrompi);

        function chiudi() {
            interrompi();
            lista.classList.add('d-none');
            lista.textContent = '';
            stato.textContent = '';
        }

        function annullaConferma() {
            conferma.classList.add('d-none');
            conferma.textContent = '';
        }

        function chiediConferma(socio) {
            chiudi();
            conferma.textContent = '';
            var testo = document.createElement('div');
            testo.className = 'mb-2';
            testo.textContent = 'Registrare ' + socio.nome + (socio.numero_socio ? ' (n. ' + socio.numero_socio + ')' : '') + '?';
            var ok = document.createElement('button');
            ok.type = 'button';
            ok.className = 'btn btn-success btn-sm me-2';
            ok.textContent = 'Conferma';
            var no = document.createElement('button');
            no.type = 'button';
            no.className = 'btn btn-outline-secondary btn-sm';
            no.textContent = 'Annulla';
            ok.addEventListener('click', function () {
                annullaConferma();
                input.value = '';
                opzioni.onScelta(socio);
            });
            no.addEventListener('click', function () {
                annullaConferma();
                input.focus();
            });
            conferma.appendChild(testo);
            conferma.appendChild(ok);
            conferma.appendChild(no);
            conferma.classList.remove('d-none');
            ok.focus();
        }

        function mostra(risultati) {
            lista.textContent = '';
            if (!risultati.length) {
                var vuoto = document.createElement('div');
                vuoto.className = 'list-group-item small text-muted';
                vuoto.textContent = 'Nessun socio trovato.';
                lista.appendChild(vuoto);
            }
            risultati.forEach(function (socio) {
                var voce = document.createElement('button');
                voce.type = 'button';
                voce.className = 'list-group-item list-group-item-action';
                voce.textContent = socio.nome + (socio.numero_socio ? ' · n. ' + socio.numero_socio : '');
                if (socio.contatto) {
                    var dettaglio = document.createElement('small');
                    dettaglio.className = 'd-block text-muted';
                    dettaglio.textContent = socio.contatto;
                    voce.appendChild(dettaglio);
                }
                voce.addEventListener('click', function () { chiediConferma(socio); });
                lista.appendChild(voce);
            });
            lista.classList.remove('d-none');
            stato.textContent = quanti(risultati.length);
        }

        frecce(input, lista, chiudi);

        input.addEventListener('input', function () {
            interrompi();
            annullaConferma();
            var q = input.value.trim();
            if (q.length < MIN || sembraUnCodice(q)) { chiudi(); return; }

            timer = setTimeout(function () {
                var numero = ++ultimaRichiesta;
                var url = opzioni.url + (opzioni.url.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q);
                fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : { risultati: [] }; })
                    .then(function (data) {
                        // Solo la risposta all'ultima ricerca, e solo se il campo non è cambiato nel frattempo
                        if (numero !== ultimaRichiesta || input.value.trim() !== q) return;
                        mostra(data.risultati || []);
                    })
                    .catch(function () { if (numero === ultimaRichiesta) chiudi(); });
            }, ATTESA_MS);
        });

        // Invio, Esc o un nuovo codice chiudono il menu senza bloccare il form
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' || e.key === 'Enter') chiudi();
        });
        document.addEventListener('click', function (e) {
            if (!box.contains(e.target) && e.target !== input) chiudi();
        });

        return { chiudi: chiudi };
    }

    window.RicercaSociCheckin = { collega: collega, frecce: frecce, quanti: quanti, sembraUnCodice: sembraUnCodice };
})(window, document);
