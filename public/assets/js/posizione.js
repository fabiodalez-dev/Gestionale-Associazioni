/*
 * Pulsante «Usa la mia posizione» accanto a un campo di coordinate (#421).
 * La posizione si chiede solo al clic e finisce solo nella casella: parte con
 * il modulo quando la persona lo invia. Senza geolocalizzazione, o su una
 * pagina non sicura, il pulsante non compare e si scrive a mano.
 */
(function () {
    'use strict';

    if (!('geolocation' in navigator) || !window.isSecureContext) {
        return;
    }

    document.querySelectorAll('[data-posizione]').forEach(function (pulsante) {
        const campo = document.getElementById(pulsante.dataset.posizione);
        const stato = document.getElementById(pulsante.dataset.stato);
        if (!campo || !stato) {
            return;
        }
        pulsante.hidden = false;
        pulsante.addEventListener('click', function () {
            pulsante.disabled = true;
            stato.textContent = pulsante.dataset.attesa;
            navigator.geolocation.getCurrentPosition(function (posizione) {
                campo.value = posizione.coords.latitude.toFixed(6) + ', ' + posizione.coords.longitude.toFixed(6);
                campo.dispatchEvent(new Event('change', { bubbles: true }));
                stato.textContent = pulsante.dataset.fatto.replace(':metri', Math.round(posizione.coords.accuracy));
                pulsante.disabled = false;
            }, function () {
                stato.textContent = pulsante.dataset.errore;
                pulsante.disabled = false;
            }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
        });
    });
})();
