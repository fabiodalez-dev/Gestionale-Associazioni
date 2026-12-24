<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Etichette</title>
    <style>
        @page { margin: 0; }
        * { font-family: DejaVu Sans, sans-serif; margin: 0; padding: 0; }
        .foglio { position: relative; width: 210mm; height: 296mm; overflow: hidden; }
        .nuovo { page-break-before: always; }
        .etichetta { position: absolute; overflow: hidden; }
        .contenuto { position: absolute; left: 6mm; right: 4mm; top: 6mm; bottom: 3mm; font-size: 9pt; line-height: 1.35; }
    </style>
</head>
<body>
@foreach ($fogli as $celle)
    <div class="foglio {{ $loop->first ? '' : 'nuovo' }}">
        @foreach ($celle as $cella)
            <div class="etichetta" style="left: {{ $cella['x'] }}mm; top: {{ $cella['y'] }}mm; width: {{ $foglio->larghezza() }}mm; height: {{ $foglio->altezza() }}mm;">
                <div class="contenuto">@foreach ($cella['righe'] as $riga){{ $riga }}@unless ($loop->last)<br>@endunless @endforeach</div>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
