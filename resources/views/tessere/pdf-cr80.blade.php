<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Tessere CR80 — {{ $associazione->nome }}</title>
    {{-- Formato CR80 (85,6 × 53,98 mm, issue #47): una card per pagina, la carta la imposta FormatoStampaTessera --}}
    <style>
        @page { margin: 0; }
        @include('tessere.partials.card-pdf-stili')
        /* 85,6 × 53,98 mm meno il padding; un filo più bassa della carta per non sforare nella pagina dopo */
        .card { position: relative; width: 79.6mm; height: 48mm; padding: 2.5mm 3mm; overflow: hidden; page-break-after: always; }
        .card:last-child { page-break-after: avoid; }
    </style>
</head>
<body>
    @foreach ($pagine as $pagina)
        <div class="card">
            @include('tessere.partials.card-pdf', ['pagina' => $pagina])
        </div>
    @endforeach
</body>
</html>
