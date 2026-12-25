@php
    // Geometria del foglio da FormatoStampaTessera::layout() (mm)
    $cardW = $layout['larghezza'];
    $cardH = $layout['altezza'];
    $ultimoX = end($layout['tagli_x']);
    $ultimoY = end($layout['tagli_y']);
    // Con un retro (issue #209) ogni foglio è seguito da quello dei retri, con
    // le due colonne scambiate: stampando fronte e retro sul lato lungo combaciano
    $facce = $pagine->contains(fn ($pagina) => ($pagina['disegno']['retro'] ?? null) !== null) ? ['fronte', 'retro'] : ['fronte'];
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Tessere A4 da 10 — {{ $associazione->nome }}</title>
    {{--
        Foglio A4 verticale da 10 biglietti 85 × 55 mm (2 × 5, issue #47), margini
        15 mm ai lati, 11 mm in alto e in basso, 10 mm tra le colonne: il formato dei
        fogli prefustellati. Le card stanno a posizioni assolute, con il bordo
        tratteggiato come linea di taglio e le crocini nei margini.
    --}}
    <style>
        @page { margin: 0; }
        @include('tessere.partials.card-pdf-stili')
        .foglio { position: relative; width: 210mm; height: 296mm; page-break-after: always; }
        .foglio:last-child { page-break-after: avoid; }
        /* Dimensioni del contenuto: la card esterna (padding e bordo compresi) resta di {{ $cardW }} × {{ $cardH }} mm */
        .card { position: absolute; width: {{ $cardW - 6.4 }}mm; height: {{ $cardH - 5.4 }}mm; padding: 2.5mm 3mm; overflow: hidden; border: 0.2mm dashed #999; }
        .crocino-v { position: absolute; width: 0; height: 7mm; border-left: 0.2mm solid #666; }
        .crocino-h { position: absolute; height: 0; width: 10mm; border-top: 0.2mm solid #666; }
@if ($pagine->contains(fn ($pagina) => isset($pagina['disegno'])))
        /* Tessera disegnata (issue #209): fino al taglio, senza bordo tratteggiato; per tagliare restano le crocini */
        @include('tessere.partials.card-disegno-stili')
        .td-carta { position: absolute; width: {{ $cardW }}mm; height: {{ $cardH }}mm; overflow: hidden; }
@endif
    </style>
</head>
<body>
    @foreach ($pagine->values()->chunk($layout['card_per_pagina']) as $foglio)
@foreach ($facce as $faccia)
        <div class="foglio">
            @foreach ($layout['tagli_x'] as $x)
                <div class="crocino-v" style="left: {{ $x }}mm; top: 2mm;"></div>
                <div class="crocino-v" style="left: {{ $x }}mm; top: {{ $ultimoY + 2 }}mm;"></div>
            @endforeach
            @foreach ($layout['tagli_y'] as $y)
                <div class="crocino-h" style="top: {{ $y }}mm; left: 3mm;"></div>
                <div class="crocino-h" style="top: {{ $y }}mm; left: {{ $ultimoX + 2 }}mm;"></div>
            @endforeach

            @foreach ($foglio->values() as $i => $pagina)
@if (($pagina['disegno'][$faccia] ?? null) !== null)
                @php $posto = $layout['posizioni'][$faccia === 'retro' ? $i ^ 1 : $i]; @endphp
                <div class="td-carta" style="left: {{ $posto['left'] }}mm; top: {{ $posto['top'] }}mm;">@include('tessere.partials.card-disegno', ['lato' => $pagina['disegno'][$faccia]])</div>
@elseif (! isset($pagina['disegno']) && $faccia === 'fronte')
                <div class="card" style="left: {{ $layout['posizioni'][$i]['left'] }}mm; top: {{ $layout['posizioni'][$i]['top'] }}mm;">
                    @include('tessere.partials.card-pdf', ['pagina' => $pagina])
                </div>
@endif
            @endforeach
        </div>
@endforeach
    @endforeach
</body>
</html>
