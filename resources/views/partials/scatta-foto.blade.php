{{--
    Pulsante "Scatta" accanto a un input file: apre direttamente la
    fotocamera posteriore sul telefono. Visibile solo con puntatore
    grossolano (touch, CSS .scatta-foto); l'input principale resta com'è,
    senza capture, per scegliere un file dalla galleria o dal disco.

    Il file scattato viene copiato nell'input principale da main.js
    (DataTransfer): sostituisce la scelta, oppure si aggiunge alla lista
    se l'input principale è multiple (galleria eventi).

    Parametri:
    - $per: id dell'input file principale (obbligatorio)
--}}
<label class="btn btn-sm btn-outline-secondary scatta-foto mt-2 mb-0" data-scatta-foto>
    <i class="bi bi-camera me-1" aria-hidden="true"></i>Scatta
    <input type="file" class="visually-hidden" accept="image/*" capture="environment"
           data-scatta-per="{{ $per }}" aria-label="Scatta una foto con la fotocamera">
</label>
