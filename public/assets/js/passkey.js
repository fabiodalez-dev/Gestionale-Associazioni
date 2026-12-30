// Passkey dell'area soci: accesso (#passkey-entra) e registrazione (#passkey-aggiungi)
(function () {
    'use strict';

    function byte(testo) {
        var base64 = testo.replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(base64), function (c) { return c.charCodeAt(0); });
    }

    function testo(buffer) {
        var stringa = '';
        new Uint8Array(buffer).forEach(function (b) { stringa += String.fromCharCode(b); });
        return btoa(stringa).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function chiavi(elenco) {
        return (elenco || []).map(function (c) { return Object.assign({}, c, { id: byte(c.id) }); });
    }

    async function manda(url, corpo) {
        var risposta = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: JSON.stringify(corpo)
        });
        var dati = await risposta.json().catch(function () { return {}; });
        if (!risposta.ok) {
            var errore = new Error(dati.errors ? Object.values(dati.errors)[0][0] : (risposta.status === 429 ? 'Troppi tentativi: riprova tra un minuto.' : 'Qualcosa non ha funzionato: ricarica la pagina e riprova.'));
            errore.nostro = true;
            errore.password = !!(dati.errors && dati.errors.passkey_password);
            throw errore;
        }
        return dati;
    }

    function prepara(id, azione) {
        var riquadro = document.getElementById(id);
        if (!riquadro || !window.PublicKeyCredential || window.location.origin !== riquadro.dataset.origine) {
            return;
        }
        var bottone = riquadro.querySelector('button'), esito = riquadro.querySelector('[role="status"]');
        riquadro.hidden = false;
        riquadro.addEventListener('submit', async function (evento) {
            evento.preventDefault();
            bottone.disabled = true;
            esito.textContent = '';
            try {
                window.location.href = (await azione(riquadro)).url;
                // Stessa pagina, con un'ancora: cambiando solo quella non si ricarica
                if (riquadro.dataset.ricarica) { window.location.reload(); }
            } catch (e) {
                esito.textContent = e.nostro ? e.message
                    : (e.name === 'InvalidStateError' ? 'Questo dispositivo ha già una tua passkey.' : 'Operazione annullata, o non riuscita sul dispositivo.');
                bottone.disabled = false;
            }
        });
    }

    prepara('passkey-entra', async function (riquadro) {
        var opzioni = await manda(riquadro.dataset.opzioni, {});
        opzioni.challenge = byte(opzioni.challenge);
        opzioni.allowCredentials = chiavi(opzioni.allowCredentials);
        var c = await navigator.credentials.get({ publicKey: opzioni });
        return manda(riquadro.action, { credenziale: { id: c.id, rawId: testo(c.rawId), type: c.type, response: {
            clientDataJSON: testo(c.response.clientDataJSON),
            authenticatorData: testo(c.response.authenticatorData),
            signature: testo(c.response.signature),
            userHandle: c.response.userHandle ? testo(c.response.userHandle) : null
        } } });
    });

    prepara('passkey-aggiungi', async function (riquadro) {
        var password = riquadro.querySelector('[name="password"]');
        var opzioni = await manda(riquadro.dataset.opzioni, { password: password.value || null }).catch(function (e) {
            // La conferma è scaduta mentre la pagina era aperta
            if (e.password) {
                riquadro.querySelector('[data-password]').hidden = false;
                password.required = true;
                password.focus();
            }
            throw e;
        });
        opzioni.challenge = byte(opzioni.challenge);
        opzioni.user.id = byte(opzioni.user.id);
        opzioni.excludeCredentials = chiavi(opzioni.excludeCredentials);
        var c = await navigator.credentials.create({ publicKey: opzioni });
        return manda(riquadro.action, { nome: riquadro.querySelector('[name="nome"]').value, credenziale: { id: c.id, rawId: testo(c.rawId), type: c.type, response: {
            clientDataJSON: testo(c.response.clientDataJSON),
            attestationObject: testo(c.response.attestationObject)
        } } });
    });
})();
