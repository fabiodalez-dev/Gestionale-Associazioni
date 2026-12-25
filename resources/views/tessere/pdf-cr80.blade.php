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
@if ($pagine->contains(fn ($pagina) => isset($pagina['disegno'])))
        /* Tessera disegnata (issue #209): tutta la carta, senza margini */
        @include('tessere.partials.card-disegno-stili')
        .td-carta { position: relative; width: 85.6mm; height: 53.97mm; overflow: hidden; page-break-after: always; }
        .td-carta:last-child { page-break-after: avoid; }
@endif
    </style>
</head>
<body>
@php
    // Se qualche tessera ha il retro ce l'hanno tutte, anche bianco: nella
    // stampa fronte e retro ogni carta prende due pagine
    $conRetro = $pagine->contains(fn ($pagina) => ($pagina['disegno']['retro'] ?? null) !== null);
@endphp
    @foreach ($pagine as $pagina)
@if (isset($pagina['disegno']))
        <div class="td-carta">@include('tessere.partials.card-disegno', ['lato' => $pagina['disegno']['fronte']])</div>
@else
        <div class="card">
            @include('tessere.partials.card-pdf', ['pagina' => $pagina])
        </div>
@endif
@if ($conRetro)
        <div class="td-carta">@if (($pagina['disegno']['retro'] ?? null) !== null)@include('tessere.partials.card-disegno', ['lato' => $pagina['disegno']['retro']])@endif</div>
@endif
    @endforeach
</body>
</html>
