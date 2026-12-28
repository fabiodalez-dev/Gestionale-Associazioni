{{-- Altezza della pagina al sito che la mostra, e link che restano nell'iframe --}}
<script @cspNonce>
    (function () {
        // Filtri e pagine dell'elenco restano qui; tutto il resto apre la pagina intera (base target)
        document.addEventListener('click', function (evento) {
            var link = evento.target.closest('a[href]');
            if (!link) return;
            var url = new URL(link.href, location.href);
            if (url.origin === location.origin && url.searchParams.get('incorporato') === '1') link.target = '_self';
        }, true);
        if (window.parent === window) return;
        var ultima = 0;
        function manda() {
            var altezza = Math.ceil(document.body.getBoundingClientRect().height);
            if (altezza === ultima) return;
            ultima = altezza;
            // A chiunque la mostri: l'altezza non è un dato riservato e il sito può essere in https anche se scritto in http
            window.parent.postMessage({ tipo: 'gestionale-altezza', altezza: altezza }, '*');
        }
        if (window.ResizeObserver) new ResizeObserver(manda).observe(document.body);
        window.addEventListener('load', manda);
        manda();
    })();
</script>
