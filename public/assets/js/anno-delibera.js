/*
 * Avviso «per quale anno creare quota e tessera» (issue #268): compare se la
 * data della delibera cade in un anno sociale già finito. Vedi
 * iscrizioni/_anno-delibera.blade.php; il server rifà gli stessi controlli.
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-anno-delibera]').forEach(function (avviso) {
        const modulo = avviso.closest('form');
        const data = modulo.querySelector('[name="delibera_data"]');
        const quota = modulo.querySelector('[name="genera_quota"][type="checkbox"]');
        const [sceltaInCorso, sceltaFinito] = avviso.querySelectorAll('[name="anno_tesseramento"]');
        const riquadroScadenza = modulo.querySelector('[data-scadenza-quota]');
        const scadenza = riquadroScadenza.querySelector('[name="quota_scadenza"]');
        const regola = riquadroScadenza.querySelector('[data-scadenza-regola]');
        // Solo verso la fine dell'anno: quota e tessera per l'anno dopo (issue #286)
        const riquadroProssimo = modulo.querySelector('[data-anno-prossimo]');
        const sceltaProssimo = riquadroProssimo && riquadroProssimo.querySelector('input');
        const inCorso = Number(avviso.dataset.inCorso);
        const cifre = Number(avviso.dataset.cifre);

        /** Come AnnoSociale::etichetta(): 2026, 2026/27 o 2026/2027. */
        function etichetta(anno) {
            return cifre ? anno + '/' + String(anno + 1).slice(-cifre) : String(anno);
        }

        /** Anno sociale della data; mentre si scrive l'anno la data può essere del 0002. */
        function annoDelibera() {
            const giorno = data.value;
            if (giorno < '1900') {
                return inCorso;
            }
            return Number(giorno.slice(0, 4)) - (giorno.slice(5) < avviso.dataset.inizio ? 1 : 0);
        }

        function aggiorna() {
            const anno = annoDelibera();
            const diversi = anno < inCorso;
            avviso.hidden = !diversi;
            sceltaInCorso.disabled = sceltaFinito.disabled = !diversi;
            if (diversi) {
                sceltaFinito.value = anno;
                avviso.querySelectorAll('[data-anno-finito]').forEach(function (el) { el.textContent = etichetta(anno); });
            } else {
                sceltaInCorso.checked = true;
            }
            if (riquadroProssimo) {
                riquadroProssimo.hidden = sceltaProssimo.disabled = diversi;
            }
            const scelto = diversi ? (sceltaFinito.checked ? anno : inCorso) : inCorso + (sceltaProssimo && sceltaProssimo.checked ? 1 : 0);
            // Per l'anno finito la data serve; altrimenti, vuota, vale il termine dell'associazione
            riquadroScadenza.hidden = scadenza.disabled = !quota.checked;
            scadenza.required = regola.hidden = diversi && sceltaFinito.checked;
            modulo.querySelectorAll('[data-testo-anno]').forEach(function (el) {
                el.textContent = el.dataset.testoAnno.replace('{anno}', etichetta(scelto));
            });
        }

        modulo.addEventListener('change', aggiorna);
        aggiorna();
    });
})();
