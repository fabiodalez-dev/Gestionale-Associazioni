/*
 * Dettatura vocale nei campi con data-dettatura (issue #213).
 *
 * L'audio non esce mai dal dispositivo. processLocally da solo non basta: un
 * browser che non lo conosce lo ignora e può mandare la voce a un servizio
 * remoto. Per questo il pulsante compare solo se il browser ha sia
 * processLocally sia SpeechRecognition.available(), e non c'è nessun secondo
 * tentativo in remoto: a ogni errore ci si ferma e si scrive da tastiera.
 *
 * Il campo è una textarea oppure il contenitore di un editor GrapesJS.
 * Il testo provvisorio resta accanto al pulsante, nel campo entra solo quello
 * finale. Lo script arriva soltanto a chi può dettare (partials/dettatura).
 */
(function () {
    'use strict';

    const LINGUA = 'it-IT';
    // Testo che l'editor mette in un blocco appena trascinato
    const SEGNAPOSTO = 'Insert your text here';
    const LOCALE = { langs: [LINGUA], processLocally: true };
    const SILENZIO_MS = 30000;
    // Dopo lo stop il browser consegna le ultime parole: oltre questo tempo non si aspettano più
    const CODA_MS = 3000;
    const TASTIERA = ' Scrivi da tastiera.';
    const NON_DISPONIBILE = 'Qui il riconoscimento della voce sul dispositivo non è disponibile.' + TASTIERA;
    const SILENZIO = 'Fermata: non sento parlare.';
    const ERRORI = {
        'no-speech': SILENZIO,
        'audio-capture': 'Non trovo un microfono che funziona.' + TASTIERA,
        'not-allowed': 'Il browser non può usare il microfono: controlla il permesso accanto all\'indirizzo della pagina.',
        'service-not-allowed': NON_DISPONIBILE,
        'language-not-supported': NON_DISPONIBILE,
    };

    const Riconoscimento = window.SpeechRecognition;
    const nodi = document.querySelectorAll('[data-dettatura]');
    if (!nodi.length || !Riconoscimento || !('processLocally' in Riconoscimento.prototype) || typeof Riconoscimento.available !== 'function') {
        return;
    }

    /** Stato del pacchetto dell'italiano, lo stesso per tutti i campi. */
    let pacchetto = 'unavailable';
    let scaricando = false;
    /** Dettatura in corso: { contiene, ascolta, ferma } */
    let attiva = null;

    function crea(tag, classi, testo) {
        const el = document.createElement(tag);
        el.className = classi;
        el.textContent = testo || '';
        return el;
    }

    function conSpazi(prima, testo, dopo) {
        const inizio = prima && !/[\s([{«“'’/]$/.test(prima) && !/^[.,;:!?)\]}»”%]/.test(testo) ? ' ' : '';
        const fine = dopo && !/^[\s.,;:!?)\]}»”]/.test(dopo) ? ' ' : '';

        return inizio + testo + fine;
    }

    /** Scrive nel punto del cursore come farebbe la tastiera, così «annulla» funziona, e ridà il focus a chi lo aveva. */
    function digita(el, testo) {
        const prima = document.activeElement;
        el.focus({ preventScroll: true });
        const scritto = el.ownerDocument.execCommand('insertText', false, testo);
        if (prima && prima !== document.body && prima !== document.activeElement) {
            prima.focus({ preventScroll: true });
        }

        return scritto;
    }

    /** I campi hanno: prepara(), scrivi(testo) che dice se c'era spazio, finestra() dove ascoltare i tasti. */
    function campoTesto(campo) {
        let usato = false;
        campo.addEventListener('focus', function () { usato = true; });

        return {
            finestra: function () { return null; },
            prepara: function () {
                if (!usato) {
                    campo.setSelectionRange(campo.value.length, campo.value.length);
                }
                campo.focus();
            },
            scrivi: function (testo) {
                const da = campo.selectionStart;
                const a = campo.selectionEnd;
                const intero = conSpazi(campo.value.slice(0, da), testo, campo.value.slice(a));
                const liberi = campo.maxLength < 0 ? Infinity : campo.maxLength - campo.value.length + a - da;
                const entra = intero.slice(0, Math.max(liberi, 0));
                if (entra && !digita(campo, entra)) {
                    campo.setRangeText(entra, da, a, 'end');
                    campo.dispatchEvent(new Event('input', { bubbles: true }));
                }
                campo.dispatchEvent(new Event('change', { bubbles: true }));

                return entra === intero;
            },
        };
    }

    function campoEditor(nodo) {
        const editor = ((window.grapesjs || {}).editors || []).find(function (e) { return e.getContainer() === nodo; });

        return editor && {
            finestra: function () { return editor.Canvas.getWindow(); },
            prepara: function () {},
            scrivi: function (testo) {
                const aperto = editor.getModel().getEditing();
                const el = aperto && aperto.getEl();
                const cursore = el && el.ownerDocument.getSelection();
                if (cursore && cursore.rangeCount && el.contains(cursore.anchorNode)) {
                    // Un blocco appena trascinato si apre con il testo di esempio: la prima frase lo sostituisce
                    if (el.textContent.trim() === SEGNAPOSTO) {
                        cursore.selectAllChildren(el);
                    }
                    const scelta = cursore.getRangeAt(0);
                    const prima = scelta.cloneRange();
                    prima.selectNodeContents(el);
                    prima.setEnd(scelta.startContainer, scelta.startOffset);
                    const dopo = scelta.cloneRange();
                    dopo.selectNodeContents(el);
                    dopo.setStart(scelta.endContainer, scelta.endOffset);
                    digita(el, conSpazi(prima.toString(), testo, dopo.toString()));

                    return true;
                }

                // Nessun testo aperto: in fondo al blocco scelto, altrimenti in un blocco nuovo.
                // Come textnode l'editor lo tratta da testo, mai da HTML
                const scelto = editor.getSelected();
                if (scelto && scelto.isInstanceOf('text')) {
                    // Un blocco non ancora modificato tiene il testo a parte, e nell'email non uscirebbe insieme alla frase
                    const intatto = scelto.get('content');
                    if (intatto) {
                        scelto.set('content', '');
                        scelto.components(intatto === SEGNAPOSTO ? '' : intatto);
                    }
                    scelto.append({ type: 'textnode', content: conSpazi(scelto.getEl() ? scelto.getEl().textContent : '', testo, '') });
                } else {
                    editor.select(editor.addComponents({ type: 'text', tagName: 'p', components: [{ type: 'textnode', content: testo }] })[0], { scroll: true });
                }

                return true;
            },
        };
    }

    function collega(nodo) {
        const campo = nodo instanceof HTMLTextAreaElement ? campoTesto(nodo) : campoEditor(nodo);
        if (!campo) {
            return;
        }

        const nome = nodo.dataset.dettatura || (nodo.labels && nodo.labels[0] ? nodo.labels[0].textContent.replaceAll('*', '').trim() : '');
        const riquadro = crea('div', 'dettatura');
        const pulsante = crea('button', 'btn btn-sm btn-outline-secondary');
        const icona = crea('i', 'bi bi-mic me-1');
        const stato = crea('span', 'dettatura-stato');
        const scarica = crea('button', 'btn btn-sm btn-primary', 'Scarica');
        const rinuncia = crea('button', 'btn btn-sm btn-outline-secondary', 'Non ora');
        const bozza = crea('span', 'dettatura-bozza');
        pulsante.type = scarica.type = rinuncia.type = 'button';
        pulsante.setAttribute('aria-pressed', 'false');
        icona.setAttribute('aria-hidden', 'true');
        pulsante.setAttribute('aria-label', nome ? 'Detta: ' + nome : 'Detta');
        pulsante.append(icona, 'Detta');
        stato.setAttribute('role', 'status');
        bozza.setAttribute('aria-hidden', 'true');
        scarica.hidden = rinuncia.hidden = true;
        riquadro.append(pulsante, stato, scarica, rinuncia, bozza);
        if (nodo instanceof HTMLTextAreaElement) {
            nodo.after(riquadro);
        } else {
            nodo.before(riquadro);
        }

        function mostra(testo, errore) {
            stato.textContent = testo;
            stato.classList.toggle('errore', Boolean(errore));
        }

        function chiedi(si) {
            scarica.hidden = rinuncia.hidden = !si;
        }

        function aspetto(premuto, ascolta) {
            pulsante.setAttribute('aria-pressed', String(premuto));
            pulsante.classList.toggle('btn-danger', premuto);
            pulsante.classList.toggle('btn-outline-secondary', !premuto);
            icona.classList.toggle('bi-mic-fill', premuto);
            icona.classList.toggle('bi-mic', !premuto);
            riquadro.classList.toggle('ascolta', ascolta);
            nodo.classList.toggle('dettatura-campo', ascolta);
        }

        function avvia() {
            if (attiva) {
                attiva.ferma('', true);
            }

            let voce;
            try {
                voce = new Riconoscimento();
                voce.processLocally = true;
                voce.lang = LINGUA;
                voce.continuous = true;
                voce.interimResults = true;
            } catch (e) {
                voce = null;
            }
            // Ultimo controllo prima di aprire il microfono
            if (!voce || voce.processLocally !== true) {
                mostra(NON_DISPONIBILE, true);
                return;
            }

            const finestra = campo.finestra();
            let timer = null;
            let finita = false;
            const questa = {
                ascolta: true,
                editor: Boolean(finestra),
                contiene: function (el) { return nodo.contains(el) || riquadro.contains(el); },
                /** subito: non aspetta il browser, per esempio perché il modulo sta partendo. */
                ferma: function (testo, subito) {
                    if (subito) {
                        chiudi(testo);
                        voce.abort();
                    } else if (questa.ascolta) {
                        questa.ascolta = false;
                        aspetto(false, false);
                        mostra(testo);
                        clearTimeout(timer);
                        timer = setTimeout(function () { questa.ferma(testo, true); }, CODA_MS);
                        voce.stop();
                    }
                },
            };

            function chiudi(testo, errore) {
                if (finita) {
                    return;
                }
                finita = true;
                clearTimeout(timer);
                // Le parole già mostrate non si perdono: chi preme «Salva» le ha viste
                if (bozza.textContent) {
                    campo.scrivi(bozza.textContent);
                }
                if (finestra) {
                    finestra.removeEventListener('keydown', esc, true);
                }
                if (attiva === questa) {
                    attiva = null;
                }
                bozza.textContent = '';
                aspetto(false, false);
                mostra(testo, errore);
            }

            function aspettaVoce() {
                if (questa.ascolta) {
                    clearTimeout(timer);
                    timer = setTimeout(function () { questa.ferma(SILENZIO); }, SILENZIO_MS);
                }
            }

            voce.onstart = function () {
                if (!finita && questa.ascolta) {
                    aspetto(true, true);
                    mostra('Sto ascoltando. Esc per fermare.');
                    aspettaVoce();
                }
            };
            voce.onspeechstart = aspettaVoce;
            voce.onresult = function (e) {
                if (finita) {
                    return;
                }
                aspettaVoce();
                const provvisorio = [];
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    const testo = e.results[i][0].transcript.trim();
                    if (!e.results[i].isFinal) {
                        provvisorio.push(testo);
                    } else if (testo && !campo.scrivi(testo)) {
                        bozza.textContent = '';
                        questa.ferma('Il campo è pieno: le ultime parole non ci sono entrate.', true);
                        return;
                    }
                }
                bozza.textContent = provvisorio.join(' ');
            };
            voce.onerror = function (e) {
                if (!finita) {
                    chiudi(ERRORI[e.error] || 'La dettatura si è fermata per un errore.' + TASTIERA, e.error !== 'no-speech');
                    voce.abort();
                }
            };
            voce.onend = function () { chiudi(questa.ascolta ? 'Dettatura finita.' : stato.textContent); };

            attiva = questa;
            chiedi(false);
            aspetto(true, false);
            mostra('Aspetto il microfono…');
            campo.prepara();
            if (finestra) {
                finestra.addEventListener('keydown', esc, true);
            }
            try {
                voce.start();
            } catch (e) {
                chiudi(NON_DISPONIBILE, true);
            }
        }

        async function installa() {
            if (scaricando) {
                return;
            }
            scaricando = true;
            chiedi(false);
            pulsante.focus();
            mostra('Scarico il pacchetto dell\'italiano…');
            try {
                pacchetto = await Riconoscimento.install(LOCALE) ? await Riconoscimento.available(LOCALE) : pacchetto;
            } catch (e) {
                // Resta com'era: si può riprovare
            }
            scaricando = false;
            if (pacchetto === 'available') {
                mostra('Pronto: premi «Detta» e parla.');
            } else {
                mostra('Il pacchetto dell\'italiano non è stato installato. Riprova più tardi o scrivi da tastiera.', true);
            }
        }

        // Il clic non toglie il cursore dal campo, e l'editor non chiude il testo che si sta scrivendo
        riquadro.addEventListener('mousedown', function (e) {
            e.preventDefault();
            e.stopPropagation();
        });
        pulsante.addEventListener('click', function () {
            if (attiva && attiva.ascolta && attiva.contiene(pulsante)) {
                attiva.ferma('Dettatura fermata.');
            } else if (pacchetto === 'available') {
                avvia();
            } else if (!scaricando) {
                // Domanda nella pagina e non window.confirm: install() vuole un clic appena fatto
                mostra('Serve il pacchetto dell\'italiano: se manca, il browser lo scarica una volta sola. Continuare?');
                chiedi(true);
                scarica.focus();
            }
        });
        scarica.addEventListener('click', installa);
        rinuncia.addEventListener('click', function () {
            chiedi(false);
            mostra('');
            pulsante.focus();
        });
    }

    function ferma(subito) {
        if (attiva) {
            attiva.ferma(subito ? '' : 'Dettatura fermata.', subito);
        }
    }

    /** Esc ferma la dettatura e basta: non chiude anche la finestra con il testo. */
    function esc(e) {
        if (e.key === 'Escape' && attiva && attiva.ascolta) {
            e.preventDefault();
            e.stopImmediatePropagation();
            ferma(false);
        }
    }

    window.addEventListener('keydown', esc, true);
    window.addEventListener('pagehide', function () { ferma(true); });
    document.addEventListener('submit', function () { ferma(true); }, true);
    // Un clic fuori chiude il testo aperto nell'editor: le ultime parole si scrivono prima, dove sta il cursore
    document.addEventListener('pointerdown', function (e) {
        if (attiva && attiva.editor && !attiva.contiene(e.target)) {
            attiva.ferma('Dettatura fermata.', true);
        }
    }, true);
    document.addEventListener('hide.bs.modal', function () { ferma(true); });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            ferma(false);
        }
    });
    document.addEventListener('focusin', function (e) {
        if (attiva && !attiva.contiene(e.target)) {
            ferma(false);
        }
    });

    Riconoscimento.available(LOCALE).then(function (esito) {
        if (['available', 'downloadable', 'downloading'].includes(esito)) {
            pacchetto = esito;
            nodi.forEach(collega);
        }
    }).catch(function () {
        // Senza una risposta certa il pulsante non compare
    });
})();
