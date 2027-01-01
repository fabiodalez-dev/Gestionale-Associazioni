{{-- Dove si è arrivati con la tastiera, nelle pagine che non caricano design-system.css.
     Anello doppio, bianco e nero: si vede su sfondo chiaro, scuro e sulla testata colorata.
     Il campo del lettore tiene i suoi colori finché mostra l'esito o aspetta conferma --}}
<style>
    :focus-visible:not(.result-ok, .result-dup, .result-err, .lettore-in-attesa) { outline: 2px solid #fff !important; outline-offset: 0 !important; box-shadow: 0 0 0 4px #000 !important; }
    .form-control.lettore-in-attesa:focus-visible { box-shadow: 0 0 0 6px #000; }
</style>
