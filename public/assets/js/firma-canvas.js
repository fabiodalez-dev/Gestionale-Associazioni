/*
 * Firma nei moduli pubblici (modalità ASD/SSD, issue #83, fase 5).
 *
 * Per ogni [data-firma-modulo]: disegno sul canvas [data-firma-canvas] con i
 * pointer event (dito, penna o mouse), PNG in data URL nel campo nascosto
 * [data-firma-valore] a ogni tratto, pulsante [data-firma-cancella] per
 * ricominciare e stato letto dagli screen reader in [data-firma-stato].
 * Si segue un solo puntatore alla volta: un secondo dito (o il palmo)
 * appoggiato mentre si firma non disegna e non chiude il tratto.
 * Nessuna dipendenza esterna (CSP: solo script 'self').
 */
(function () {
    'use strict';

    var COLORE = '#111111';
    var SPESSORE = 2.2;
    // Il server accetta al massimo 2400x1200 px: 2x basta anche sugli schermi densi
    var RAPPORTO_MASSIMO = 2;

    function inizializza(blocco) {
        var canvas = blocco.querySelector('[data-firma-canvas]');
        var campo = blocco.querySelector('[data-firma-valore]');
        var stato = blocco.querySelector('[data-firma-stato]');
        var cancella = blocco.querySelector('[data-firma-cancella]');
        if (!canvas || !campo || !canvas.getContext) {
            return;
        }

        var ctx = canvas.getContext('2d');
        var disegnando = false;
        // pointerId del tratto in corso: gli altri puntatori si ignorano
        var puntatore = null;
        var haFirma = false;
        var ultimo = null;
        var larghezza = 0;

        // Niente scroll o zoom mentre si firma sul telefono
        canvas.style.touchAction = 'none';

        function dimensiona() {
            var rapporto = Math.min(window.devicePixelRatio || 1, RAPPORTO_MASSIMO);
            larghezza = canvas.clientWidth || 300;
            var altezza = canvas.clientHeight || 180;
            canvas.width = Math.round(larghezza * rapporto);
            canvas.height = Math.round(altezza * rapporto);
            ctx.setTransform(rapporto, 0, 0, rapporto, 0, 0);
            ctx.lineWidth = SPESSORE;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.strokeStyle = COLORE;
            ctx.fillStyle = COLORE;
        }

        // Nel sito in altre lingue i testi arrivano tradotti dalla pagina
        function testo(chiave, predefinito) {
            return (stato && stato.dataset[chiave]) || predefinito;
        }

        function annuncia(messaggio) {
            if (stato) {
                stato.textContent = messaggio;
            }
        }

        function salva() {
            campo.value = haFirma ? canvas.toDataURL('image/png') : '';
            annuncia(haFirma ? testo('acquisita', 'Firma acquisita.') : testo('nessuna', 'Nessuna firma.'));
        }

        function svuota() {
            ctx.save();
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.restore();
            haFirma = false;
            // Cancella toccato con un secondo dito mentre il primo disegna:
            // il tratto in corso finisce qui, altrimenti continuerebbe sul
            // canvas vuoto senza essere salvato
            disegnando = false;
            puntatore = null;
            ultimo = null;
        }

        function punto(evento) {
            var riquadro = canvas.getBoundingClientRect();
            return { x: evento.clientX - riquadro.left, y: evento.clientY - riquadro.top };
        }

        canvas.addEventListener('pointerdown', function (evento) {
            if (evento.button !== undefined && evento.button > 0) {
                return;
            }
            evento.preventDefault();
            // Un secondo dito mentre il primo firma: niente punto, niente tratto
            if (disegnando) {
                return;
            }
            disegnando = true;
            puntatore = evento.pointerId;
            ultimo = punto(evento);
            if (canvas.setPointerCapture) {
                canvas.setPointerCapture(evento.pointerId);
            }
            // Un tocco senza movimento lascia comunque un punto
            ctx.beginPath();
            ctx.arc(ultimo.x, ultimo.y, SPESSORE / 2, 0, 2 * Math.PI);
            ctx.fill();
            haFirma = true;
        });

        canvas.addEventListener('pointermove', function (evento) {
            if (!disegnando || evento.pointerId !== puntatore) {
                return;
            }
            evento.preventDefault();
            var attuale = punto(evento);
            ctx.beginPath();
            ctx.moveTo(ultimo.x, ultimo.y);
            ctx.lineTo(attuale.x, attuale.y);
            ctx.stroke();
            ultimo = attuale;
        });

        function fine(evento) {
            if (!disegnando || evento.pointerId !== puntatore) {
                return;
            }
            disegnando = false;
            puntatore = null;
            salva();
        }

        canvas.addEventListener('pointerup', fine);
        canvas.addEventListener('pointercancel', fine);
        canvas.addEventListener('lostpointercapture', fine);

        if (cancella) {
            cancella.addEventListener('click', function () {
                svuota();
                salva();
            });
        }

        // Cambio di larghezza (rotazione del telefono): il disegno non si
        // può riscalare senza deformarlo, quindi si ricomincia
        window.addEventListener('resize', function () {
            if ((canvas.clientWidth || 300) === larghezza) {
                return;
            }
            var avevaFirma = haFirma;
            dimensiona();
            svuota();
            campo.value = '';
            annuncia(avevaFirma ? testo('cambiato', 'Lo schermo è cambiato: firma di nuovo.') : testo('nessuna', 'Nessuna firma.'));
        });

        dimensiona();
        campo.value = '';
        annuncia(testo('nessuna', 'Nessuna firma.'));
    }

    function avvia() {
        var blocchi = document.querySelectorAll('[data-firma-modulo]');
        for (var i = 0; i < blocchi.length; i++) {
            inizializza(blocchi[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', avvia);
    } else {
        avvia();
    }
})();
