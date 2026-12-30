/*
 * Letture di /checkin fatte senza rete (#417): restano sul telefono e partono
 * quando torna il segnale.
 *
 * - Si salvano solo il testo letto, l'evento e l'ora: nessun dato dei soci.
 *   La chiave API non passa mai di qui.
 * - Una lettura esce dalla coda solo quando il server ha risposto su quel
 *   codice. Restano in coda gli errori che non lo riguardano: rete, chiave
 *   scaduta o senza permesso (401, 403), troppe richieste (429), guasti (5xx),
 *   evento che questa chiave non vede.
 * - Le letture rifiutate vanno in un elenco a parte, che sparisce chiudendo la
 *   scheda: il motivo può parlare del socio.
 *
 * Nessuna dipendenza, compatibile con script-src 'self'.
 */
(function (window) {
    'use strict';

    var CODA = 'checkin_coda';
    var EVENTO = 'checkin_evento';
    var RESPINTE = 'checkin_respinte';

    function leggi(dove, chiave, vuoto) {
        try {
            var valore = JSON.parse(window[dove].getItem(chiave));
            return valore === null || typeof valore !== typeof vuoto ? vuoto : valore;
        } catch (e) {
            return vuoto;
        }
    }

    /** Falso se il browser non salva (spazio finito, navigazione privata). */
    function scrivi(dove, chiave, valore) {
        try {
            window[dove].setItem(chiave, JSON.stringify(valore));
            return true;
        } catch (e) {
            return false;
        }
    }

    function elenco() {
        var coda = leggi('localStorage', CODA, []);
        return Array.isArray(coda) ? coda : [];
    }

    function respinte() {
        var righe = leggi('sessionStorage', RESPINTE, []);
        return Array.isArray(righe) ? righe : [];
    }

    function stesso(a, evento, codice) {
        return a.evento === evento && a.codice.toLowerCase() === codice.toLowerCase();
    }

    /** 'salvata', 'ripetuta' (lo stesso codice aspetta già per questo evento) o 'piena'. */
    function aggiungi(evento, titolo, codice) {
        var coda = elenco();
        codice = codice.trim();
        if (coda.some(function (r) { return stesso(r, evento, codice); })) return 'ripetuta';
        coda.push({ evento: evento, titolo: titolo, codice: codice, letto_il: new Date().toISOString() });
        return scrivi('localStorage', CODA, coda) ? 'salvata' : 'piena';
    }

    function togli(riga) {
        return scrivi('localStorage', CODA, elenco().filter(function (r) { return !stesso(r, riga.evento, riga.codice); }));
    }

    function respingi(riga, motivo) {
        var righe = respinte();
        righe.push({ titolo: riga.titolo, codice: breve(riga.codice), letto_il: riga.letto_il, motivo: motivo });
        scrivi('sessionStorage', RESPINTE, righe);
        togli(riga);
    }

    /** Un QR è un indirizzo lungo: basta la fine del codice per ritrovarlo. */
    function breve(codice) {
        if (!/^https?:/i.test(codice) && codice.length <= 24) return codice;
        var pulito = codice.split('?')[0];
        return (/verifica-biglietto/i.test(codice) ? 'Biglietto' : 'QR') + ' …' + pulito.slice(-6);
    }

    /** La risposta parla di questo codice, o conviene riprovare più tardi? */
    function daRitentare(stato, dati) {
        return stato === 401 || stato === 403 || stato === 408 || stato === 429 || stato >= 500
            || !dati || typeof dati.success !== 'boolean' || (stato === 404 && dati.code === 'not_found');
    }

    /**
     * Manda le letture una alla volta, dalla più vecchia. `invia(riga)` torna
     * una Promise con { stato, dati, attesa } e fallisce se manca la rete.
     * `registrata(riga, dati)` è chiamata per ogni ingresso accettato.
     *
     * Torna { inviate, respinte, fermata }: fermata dice perché si è smesso
     * ('rete', 'chiave', 'limite' con `attesa` in secondi, 'server') o è null.
     */
    function sincronizza(invia, registrata) {
        var esito = { inviate: 0, respinte: 0, fermata: null, attesa: 0 };
        var saltate = 0;

        function prossima() {
            var riga = elenco()[saltate];
            if (!riga) return Promise.resolve(esito);

            return invia(riga).then(function (risposta) {
                var stato = risposta.stato;
                var dati = risposta.dati;
                if (daRitentare(stato, dati)) {
                    // Evento di un'altra associazione: le altre letture possono partire
                    if (stato === 404) { saltate++; return prossima(); }
                    esito.fermata = stato === 401 || stato === 403 ? 'chiave' : (stato === 429 ? 'limite' : 'server');
                    esito.attesa = risposta.attesa || 0;
                    return esito;
                }
                if (dati.success) {
                    esito.inviate++;
                    togli(riga);
                    registrata(riga, dati);
                } else {
                    esito.respinte++;
                    respingi(riga, dati.error || 'Lettura non accettata.');
                }
                return prossima();
            }, function () {
                esito.fermata = 'rete';
                return esito;
            });
        }

        return prossima();
    }

    window.CodaCheckin = {
        elenco: elenco,
        aggiungi: aggiungi,
        daRitentare: daRitentare,
        sincronizza: sincronizza,
        respinte: respinte,
        dimenticaRespinte: function () { scrivi('sessionStorage', RESPINTE, []); },
        /** L'ultimo evento scelto, per riaprire la pagina senza rete. */
        evento: function (dati) {
            if (dati) scrivi('localStorage', EVENTO, { id: dati.id, titolo: dati.titolo, data_evento: dati.data_evento, luogo: dati.luogo });
            var salvato = leggi('localStorage', EVENTO, {});
            return salvato.id && salvato.titolo ? salvato : null;
        },
        /** Uscita: sul telefono non resta niente. */
        svuota: function () {
            [CODA, EVENTO].forEach(function (k) { try { window.localStorage.removeItem(k); } catch (e) { /* niente da togliere */ } });
            try {
                Object.keys(window.sessionStorage).forEach(function (k) {
                    if (k.indexOf('checkin_') === 0) window.sessionStorage.removeItem(k);
                });
            } catch (e) { /* niente da togliere */ }
        }
    };
})(window);
