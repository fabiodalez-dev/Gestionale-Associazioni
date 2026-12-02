/*
 * Catalogo eventi del mini-sito: filtri istantanei.
 *
 * Senza JavaScript il form è un normale GET. Con JavaScript la stessa rotta
 * viene richiesta con l'header X-Elenco-Eventi e restituisce solo l'elenco,
 * che sostituisce quello in pagina; l'URL resta allineato ai filtri
 * (history.replaceState) e avanti/indietro ricaricano l'elenco giusto.
 */
(function () {
    'use strict';

    var form = document.getElementById('filtri-eventi');
    var elenco = document.getElementById('elenco-eventi');
    if (!form || !elenco || !window.fetch || !window.URLSearchParams) {
        return;
    }

    var stato = document.getElementById('stato-elenco-eventi');
    var periodo = form.querySelector('[name="periodo"]');
    var intervallo = document.getElementById('filtri-intervallo');
    var controller = null;
    var timer = null;

    function mostraIntervallo() {
        if (!periodo || !intervallo) {
            return;
        }
        var visibile = periodo.value === 'intervallo';
        intervallo.hidden = !visibile;
        intervallo.querySelectorAll('input').forEach(function (input) {
            input.disabled = !visibile;
        });
    }

    function urlDalForm() {
        var parametri = new URLSearchParams(new FormData(form));
        Array.from(parametri.keys()).forEach(function (chiave) {
            if (!parametri.get(chiave)) {
                parametri.delete(chiave);
            }
        });
        var query = parametri.toString();

        return form.action + (query ? '?' + query : '');
    }

    function annuncia(testo) {
        if (stato) {
            stato.textContent = testo;
        }
    }

    function carica(url, aggiornaStoria) {
        if (controller) {
            controller.abort();
        }
        controller = new AbortController();
        elenco.setAttribute('aria-busy', 'true');

        fetch(url, {
            headers: { 'X-Elenco-Eventi': '1', 'Accept': 'text/html' },
            credentials: 'same-origin',
            signal: controller.signal
        })
            .then(function (risposta) {
                if (!risposta.ok) {
                    throw new Error('HTTP ' + risposta.status);
                }
                return risposta.text();
            })
            .then(function (html) {
                elenco.innerHTML = html;
                elenco.removeAttribute('aria-busy');
                if (aggiornaStoria) {
                    history.replaceState({ catalogoEventi: true }, '', url);
                }
                var riepilogo = elenco.querySelector('[data-riepilogo-eventi]');
                annuncia(riepilogo ? riepilogo.textContent.trim() : '');
            })
            .catch(function (errore) {
                if (errore && errore.name === 'AbortError') {
                    return;
                }
                elenco.removeAttribute('aria-busy');
                // Ripiego: navigazione classica
                window.location.href = url;
            });
    }

    function aggiorna() {
        clearTimeout(timer);
        carica(urlDalForm(), true);
    }

    function compilaDaUrl() {
        var parametri = new URLSearchParams(window.location.search);
        Array.prototype.forEach.call(form.elements, function (campo) {
            if (!campo.name) {
                return;
            }
            if (campo.type === 'checkbox') {
                campo.checked = parametri.get(campo.name) === campo.value;
            } else if (campo.tagName !== 'BUTTON') {
                campo.value = parametri.get(campo.name) || '';
            }
        });
        mostraIntervallo();
    }

    form.addEventListener('submit', function (evento) {
        evento.preventDefault();
        aggiorna();
    });

    form.addEventListener('change', function (evento) {
        if (evento.target === periodo) {
            mostraIntervallo();
        }
        if (evento.target.type !== 'search') {
            aggiorna();
        }
    });

    var ricerca = form.querySelector('[name="q"]');
    if (ricerca) {
        ricerca.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(aggiorna, 350);
        });
    }

    form.querySelectorAll('[data-azzera-filtri]').forEach(function (link) {
        link.addEventListener('click', function (evento) {
            evento.preventDefault();
            azzera();
        });
    });

    function azzera() {
        form.reset();
        Array.prototype.forEach.call(form.elements, function (campo) {
            if (campo.type === 'checkbox') {
                campo.checked = false;
            } else if (campo.name && campo.tagName !== 'BUTTON') {
                campo.value = '';
            }
        });
        mostraIntervallo();
        aggiorna();
    }

    // Link dentro l'elenco: "mostra tutti" e paginazione senza ricaricare
    elenco.addEventListener('click', function (evento) {
        var link = evento.target.closest('a');
        if (!link) {
            return;
        }
        if (link.hasAttribute('data-azzera-filtri')) {
            evento.preventDefault();
            azzera();
        } else if (link.closest('[data-paginazione-eventi]')) {
            evento.preventDefault();
            carica(link.href, true);
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });

    window.addEventListener('popstate', function () {
        compilaDaUrl();
        carica(window.location.href, false);
    });

    mostraIntervallo();
})();
