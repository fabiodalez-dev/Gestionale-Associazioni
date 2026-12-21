{{--
    Campo per i lettori di codici USB (issue #51 e #64): il lettore si comporta
    come una tastiera e chiude ogni codice con Invio. Il campo resta a fuoco,
    e a ogni Invio emette sul documento l'evento "codice-letto" con
    detail = { codice, sorgente: 'usb' } (lo stesso evento può arrivare
    anche dalla fotocamera con sorgente 'camera').

    Parametri: $id (id del campo), $placeholder (facoltativo), $etichetta (facoltativa).
--}}
@php
    $idCampo = $id ?? 'lettore-codici';
@endphp
<form class="lettore-codici d-flex gap-2" data-lettore-codici="{{ $idCampo }}" autocomplete="off">
    <label for="{{ $idCampo }}" class="visually-hidden">{{ $etichetta ?? 'Codice letto' }}</label>
    <div class="input-group">
        <span class="input-group-text"><i class="bi bi-upc-scan"></i></span>
        <input type="text" id="{{ $idCampo }}" class="form-control" inputmode="text"
               placeholder="{{ $placeholder ?? 'Leggi un codice con il lettore USB o scrivilo e premi Invio' }}"
               autocapitalize="characters" spellcheck="false" style="min-height:44px;font-size:16px">
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i><span class="visually-hidden">Invia</span></button>
    </div>
</form>

@once
    @push('scripts')
        <script @cspNonce>
            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('form[data-lettore-codici]').forEach(function (form) {
                    var campo = document.getElementById(form.dataset.lettoreCodici);
                    if (!campo) return;
                    form.addEventListener('submit', function (e) {
                        e.preventDefault();
                        var codice = campo.value.trim();
                        campo.value = '';
                        campo.focus();
                        if (!codice) return;
                        document.dispatchEvent(new CustomEvent('codice-letto', { detail: { codice: codice, sorgente: 'usb' } }));
                    });
                    campo.focus();
                });
            });
        </script>
    @endpush
@endonce
