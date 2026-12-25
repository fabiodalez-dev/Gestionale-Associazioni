/*
 * Riquadro «Testo e contrasto» (partials/aspetto): la scelta vale subito, resta
 * sul dispositivo e, per chi è collegato, sul suo profilo. La applica prima del
 * paint lo script di partials/aspetto-testa.
 */
(function () {
    'use strict';

    var riquadro = document.querySelector('[data-aspetto-scelte]');
    if (!riquadro) return;

    var html = document.documentElement;
    var campi = Array.prototype.slice.call(riquadro.querySelectorAll('input'));

    function ricorda(chiave, valore) {
        try {
            if (valore === null) localStorage.removeItem(chiave);
            else localStorage.setItem(chiave, valore);
        } catch (e) { /* memoria del browser spenta: vale per questa pagina */ }
    }

    function leggi(chiave) {
        try { return localStorage.getItem(chiave); } catch (e) { return null; }
    }

    function attuale() {
        return html.getAttribute('data-aspetto') || '';
    }

    function salvaSulProfilo() {
        var url = riquadro.getAttribute('data-url');
        if (!url) return;
        var inviato = attuale();
        fetch(url, {
            method: 'PUT',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({ aspetto: inviato }),
        }).then(function (risposta) {
            if (risposta.ok && inviato === attuale()) ricorda('aspetto-da-salvare', null);
        }).catch(function () { /* senza rete: ci riprova la prossima pagina */ });
    }

    var scelte = attuale().split(' ');
    campi.forEach(function (campo) {
        campo.checked = campo.value === ''
            ? scelte.indexOf('grande') === -1 && scelte.indexOf('molto-grande') === -1
            : scelte.indexOf(campo.value) !== -1;
        campo.addEventListener('change', function () {
            var valore = campi.filter(function (c) { return c.checked && c.value !== ''; })
                .map(function (c) { return c.value; }).join(' ');
            html.setAttribute('data-aspetto', valore);
            ricorda('aspetto', valore);
            ricorda('aspetto-da-salvare', '1');
            salvaSulProfilo();
        });
    });

    // Scelto prima di entrare, per esempio nella pagina di accesso
    if (leggi('aspetto-da-salvare')) salvaSulProfilo();
})();
