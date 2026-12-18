/*
 * Firma tracciata a schermo nel modulo di iscrizione (issue #104).
 *
 * Per ogni [data-firma-modulo]: disegno sul canvas [data-firma-canvas] con i
 * pointer event (dito, penna o mouse), PNG in data URL nel campo nascosto
 * [data-firma-valore] alla fine di ogni tratto, pulsante [data-firma-cancella]
 * per ricominciare e stato letto dagli screen reader in [data-firma-stato].
 * Nessuna dipendenza esterna e nessuno script inline (CSP: 'self' + nonce).
 * Il controllo vero è sul server (AllegatiIscrizione::ricodificaFirma).
 */
(function () {
    'use strict';

    var COLORE = '#111111';
    var SPESSORE = 2.2;
    // Il server accetta al massimo 2400x1200 px e 200 KB: 2x basta anche sugli schermi densi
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
        var haFirma = false;
        var ultimo = null;
        // Il tratto segue un solo contatto: un secondo dito sul canvas non
        // sposta il punto di partenza né chiude la firma del primo
        var puntatore = null;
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

        function annuncia(testo) {
            if (stato) {
                stato.textContent = testo;
            }
        }

        function salva() {
            campo.value = haFirma ? canvas.toDataURL('image/png') : '';
            annuncia(haFirma ? 'Firma acquisita.' : 'Nessuna firma.');
        }

        function svuota() {
            ctx.save();
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.restore();
            haFirma = false;
            // Cancella toccato con un secondo dito mentre il primo disegna:
            // il tratto in corso finisce qui
            disegnando = false;
            ultimo = null;
            puntatore = null;
        }

        function punto(evento) {
            var riquadro = canvas.getBoundingClientRect();
            return { x: evento.clientX - riquadro.left, y: evento.clientY - riquadro.top };
        }

        canvas.addEventListener('pointerdown', function (evento) {
            // Solo il tasto principale del mouse
            if (evento.button !== undefined && evento.button > 0) {
                return;
            }
            evento.preventDefault();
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
            annuncia(avevaFirma ? 'Lo schermo è cambiato: firma di nuovo.' : 'Nessuna firma.');
        });

        dimensiona();
        campo.value = '';
        annuncia('Nessuna firma.');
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
