{{--
    Tema, misura del testo e contrasto prima del paint, per evitare lo sfarfallio.
    $persona: chi è collegato (Utente, Socio o Account): la scelta sul profilo
    vale su ogni dispositivo, salvo una più recente non ancora salvata.
    $tema: false nelle pagine che esistono solo chiare.
--}}
<script @cspNonce>
    (function () {
        var html = document.documentElement;
        var profilo = @json(($persona ?? null)?->aspetto);
        try {
@if ($tema ?? true)
            var t = localStorage.getItem('theme');
            if (t === 'dark' || t === 'light') html.setAttribute('data-bs-theme', t);
@endif
            if (profilo !== null && !localStorage.getItem('aspetto-da-salvare')) localStorage.setItem('aspetto', profilo);
            var a = localStorage.getItem('aspetto');
            if (a) html.setAttribute('data-aspetto', a);
        } catch (e) {
            if (profilo) html.setAttribute('data-aspetto', profilo);
        }
    })();
</script>
<link href="{{ asset('assets/css/aspetto.css') }}" rel="stylesheet">
