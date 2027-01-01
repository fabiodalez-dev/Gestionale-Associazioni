/*
 * Pagina lasciata aperta senza accesso (#475, partials/sessione-inattiva).
 *
 * Il server chiude la sessione dopo tot minuti dall'ultima richiesta: qui si
 * tiene lo stesso conto. Poco prima compare un avviso con «Resta collegato»;
 * alla scadenza i dati spariscono dallo schermo e si va al login.
 *
 * - L'ultimo contatto lo scrive il server in un cookie a ogni risposta
 *   (middleware SessioneInUso): vale per tutte le schede, e chi lavora in una
 *   non viene mandato fuori dall'altra.
 * - Contano solo le richieste vere al sito, non il mouse: è quello che conta
 *   per il server. Senza un clic non ne parte nessuna da qui, o la sessione non
 *   scadrebbe mai.
 * Nessuna dipendenza, compatibile con script-src 'self'.
 */
(function () {
    'use strict';

    var OGNI_MS = 5000;
    // Il server è già oltre il limite quando si arriva al login
    var MARGINE_MS = 3000;

    var finestra = document.getElementById('sessione-in-scadenza');
    if (!finestra || typeof finestra.showModal !== 'function') return;

    var durata = Number(finestra.dataset.minuti) * 60000;
    var avviso = Math.min(120000, durata / 5);
    var pulsante = finestra.querySelector('button');
    var esito = finestra.querySelector('[data-esito]');
    var finita = false;

    /** Quando il server ha rinnovato la sessione, con il suo orologio. */
    function delServer() {
        var trovato = document.cookie.match(/(?:^|; )sessione_contatto=(\d+)/);
        return trovato ? Number(trovato[1]) : 0;
    }

    // La pagina è appena arrivata: la differenza fra i due orologi si misura adesso
    var mio = Date.now();
    var scarto = delServer() ? mio - delServer() : 0;

    function ultimo() {
        return Math.max(mio, delServer() ? delServer() + scarto : 0);
    }

    function esci() {
        finita = true;
        // Prima si svuota la pagina: se il login non si apre, i dati non restano a schermo
        var link = document.createElement('a');
        link.href = finestra.dataset.login + '?scaduta=1';
        link.textContent = 'Login';
        link.className = 'd-block text-center p-5';
        document.body.replaceChildren(link);
        window.location.replace(link.href);
    }

    function controlla() {
        if (finita) return;
        var scade = ultimo() + durata;
        var resta = scade - Date.now();
        if (resta <= -MARGINE_MS) {
            esci();
        } else if (resta <= avviso) {
            finestra.querySelector('[data-ora]').textContent = new Date(scade).toLocaleTimeString(document.documentElement.lang || 'it', { hour: '2-digit', minute: '2-digit' });
            if (!finestra.open) {
                esito.textContent = '';
                finestra.showModal();
            }
        } else if (finestra.open) {
            finestra.close();
        }
    }

    function resta() {
        pulsante.disabled = true;
        fetch(finestra.dataset.rinnova, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok && !r.redirected ? r.json() : Promise.reject(new Error(String(r.status))); })
            .then(function (dati) {
                if (!dati.attiva) { esci(); return; }
                mio = Date.now();
                controlla();
            })
            .catch(function () { esito.textContent = finestra.dataset.errore; })
            .then(function () { pulsante.disabled = false; });
    }

    pulsante.addEventListener('click', resta);
    // Anche Esc vuol dire che c'è qualcuno
    finestra.addEventListener('cancel', function (e) {
        e.preventDefault();
        resta();
    });

    setInterval(controlla, OGNI_MS);
    // Al risveglio del computer o tornando indietro con il browser si controlla subito
    document.addEventListener('visibilitychange', controlla);
    window.addEventListener('pageshow', controlla);
    window.addEventListener('focus', controlla);
})();
