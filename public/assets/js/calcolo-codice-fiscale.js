// Codice fiscale dai dati anagrafici (issue #211). Il calcolo è sul server; qui
// si decide solo quando chiederlo e cosa mostrare.
// Form con data-calcolo-cf="URL"; il messaggio va in [data-calcolo-cf-messaggio].
// - con [data-calcolo-cf-pulsante] (modulo pubblico) si calcola solo al clic;
// - con data-calcolo-cf-auto (pannello) il codice si propone da solo, e segue i
//   dati finché nessuno lo corregge.
// Un codice scritto a mano non viene mai sostituito.
(function () {
    'use strict';

    var form = document.querySelector('form[data-calcolo-cf]');
    var campo = function (nome) { return form.querySelector('[name="' + nome + '"]'); };
    var cf = form && campo('codice_fiscale');
    var messaggio = form && form.querySelector('[data-calcolo-cf-messaggio]');
    if (!cf || !messaggio) return;

    var auto = form.hasAttribute('data-calcolo-cf-auto');
    var pulsante = form.querySelector('[data-calcolo-cf-pulsante]');
    var dati = ['nome', 'cognome', 'data_nascita', 'sesso', 'luogo_nascita', 'provincia_nascita']
        .map(campo).filter(Boolean);
    var proposto = '';
    var ultimaRichiesta = 0;
    var timer = null;
    var inviato = false;

    function scritto() { return cf.value.trim().toUpperCase(); }
    // Vuoto o con dentro ancora la nostra proposta
    function libero() { return scritto() === '' || scritto() === proposto; }

    function mostra(testo, attenzione) {
        messaggio.textContent = testo || '';
        messaggio.className = 'form-text' + (attenzione ? ' text-warning-emphasis' : '');
    }

    function scrivi(codice) {
        proposto = codice;
        if (cf.value === codice) return;
        cf.value = codice;
        var catastale = campo('codice_catastale_nascita');
        if (!codice && catastale) catastale.value = '';
        // Avvisa gli altri controlli del modulo, per esempio quello sui doppioni nel pannello
        cf.dispatchEvent(new Event('input', { bubbles: true }));
        cf.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function chiedi(alClic) {
        clearTimeout(timer);
        if (inviato) return;
        var richiesta = ++ultimaRichiesta;
        var propone = libero() && (auto || alClic);
        var corpo = new FormData();
        corpo.append('_token', campo('_token').value);
        dati.forEach(function (el) { corpo.append(el.name, el.value); });
        corpo.append('codice_fiscale', propone ? '' : scritto());

        fetch(form.dataset.calcoloCf, { method: 'POST', body: corpo, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (d) {
                // Intanto i dati o il codice possono essere cambiati
                if (richiesta !== ultimaRichiesta || (propone && !libero())) return;

                if (propone) {
                    // Senza codice nuovo la proposta di prima non vale più
                    if (d.codice || proposto) scrivi(d.codice || '');
                    mostra(auto && d.motivo === 'mancano' ? '' : d.messaggio, !d.codice);
                    return;
                }

                var c = d.controllo;
                // Nel pannello validità, data, sesso e luogo li segnala già nuova-iscrizione.js
                if (auto) { mostra(c && c.esito === 'diverso' ? c.messaggio : '', true); return; }
                if (c && c.esito === 'coerente') { mostra(c.messaggio); return; }
                mostra([c && c.messaggio, alClic && d.messaggio].filter(Boolean).join(' '), true);
            })
            .catch(function () {
                if (richiesta === ultimaRichiesta && alClic) mostra(pulsante.dataset.errore, true);
            });
    }

    function pianifica() {
        clearTimeout(timer);
        timer = setTimeout(function () { chiedi(false); }, 450);
    }

    dati.forEach(function (el) {
        el.addEventListener('change', function () {
            // La provincia ricavata dal codice non vale più se cambia il luogo
            var provincia = campo('provincia_nascita');
            if (el.name === 'luogo_nascita' && provincia && provincia.value && provincia.value === provincia.dataset.daCf) provincia.value = '';
            if (auto && libero()) pianifica();
            else if (scritto().length === 16) pianifica();
        });
    });

    cf.addEventListener('input', function () {
        if (scritto() === proposto && proposto) return;
        clearTimeout(timer);
        ultimaRichiesta++;
        mostra('');
        if (scritto().length === 16) pianifica();
    });

    // Una richiesta partita insieme all'invio farebbe sparire il messaggio della pagina dopo
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        clearTimeout(timer);
        inviato = true;
    });

    if (pulsante) {
        pulsante.hidden = false;
        pulsante.addEventListener('click', function () { chiedi(true); });
    }
})();
