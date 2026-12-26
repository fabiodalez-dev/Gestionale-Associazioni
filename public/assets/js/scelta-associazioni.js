// Ricerca e «Seleziona tutte» negli elenchi di associazioni da spuntare
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-scelta]').forEach(function (elenco) {
        const cerca = elenco.querySelector('[data-scelta-cerca]');
        if (!cerca) {
            return;
        }
        const voci = Array.from(elenco.querySelectorAll('[data-scelta-voce]'));
        const semplice = (testo) => testo.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

        cerca.addEventListener('input', function () {
            const testo = semplice(cerca.value.trim());
            voci.forEach((voce) => { voce.hidden = !semplice(voce.textContent).includes(testo); });
        });
        // Invio cerca e basta, non salva
        cerca.addEventListener('keydown', function (evento) {
            if (evento.key === 'Enter') {
                evento.preventDefault();
            }
        });
        // I pulsanti valgono per le voci trovate
        const spunta = (valore) => voci.filter((voce) => !voce.hidden).forEach((voce) => { voce.querySelector('input').checked = valore; });
        elenco.querySelector('[data-scelta-tutte]').addEventListener('click', () => spunta(true));
        elenco.querySelector('[data-scelta-nessuna]').addEventListener('click', () => spunta(false));
    });
});
