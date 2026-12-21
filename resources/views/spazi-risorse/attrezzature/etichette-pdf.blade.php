<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Etichette attrezzature</title>
    <style>
        @page { margin: 0; }
        * { font-family: DejaVu Sans, sans-serif; margin: 0; padding: 0; }
        body { margin: 0; }
        .foglio { position: relative; width: 210mm; height: 296mm; overflow: hidden; }
        .foglio.nuova-pagina { page-break-before: always; }
        .etichetta { position: absolute; overflow: hidden; }
        .contenuto { position: absolute; left: 3mm; top: 2.5mm; right: 3mm; bottom: 2.5mm; }
        .nome { font-size: 8pt; font-weight: bold; line-height: 1.15; max-height: 7mm; overflow: hidden; }
        .codice { font-size: 9pt; font-family: DejaVu Sans Mono, monospace; letter-spacing: 0.3mm; }
        .barcode { position: absolute; left: 0; bottom: 0; }
        .qr { position: absolute; right: 0; top: 0; }
    </style>
</head>
<body>
    @foreach ($pagine as $numero => $celle)
        <div class="foglio {{ $numero > 0 ? 'nuova-pagina' : '' }}">
            @foreach ($celle as $cella)
                @php
                    $l = $foglio->larghezza();
                    $h = $foglio->altezza();
                    // Il QR occupa un quadrato sul lato destro, alto quanto metà etichetta (max 22 mm)
                    $qr = min(22, ($h - 5) / 2 + 4);
                    $testoLarghezza = $l - 6 - $qr - 2;
                    $bw = round($l - 6 - ($h < 45 ? $qr + 2 : 0), 2);
                    $bh = round(max(6, min(12, $h - 5 - $qr * 0.6)), 2);
                @endphp
                <div class="etichetta" style="left: {{ $cella['x'] }}mm; top: {{ $cella['y'] }}mm; width: {{ $l }}mm; height: {{ $h }}mm;">
                    <div class="contenuto">
                        <div style="width: {{ $testoLarghezza }}mm;">
                            <div class="nome">{{ \Illuminate\Support\Str::limit($cella['attrezzatura']->nome, 60) }}</div>
                            <div class="codice">{{ $cella['codice'] }}</div>
                        </div>
                        <div class="qr" style="width: {{ $qr }}mm; height: {{ $qr }}mm;"><img src="data:image/svg+xml;base64,{{ base64_encode($cella['qrSvg']) }}" style="width: {{ $qr }}mm; height: {{ $qr }}mm;" alt=""></div>
                        @if ($cella['barcode'])
                            <div class="barcode" style="width: {{ $bw }}mm; height: {{ $bh }}mm;"><img src="data:image/svg+xml;base64,{{ base64_encode(\App\Support\Code128::svg($cella['codice'], $bw.'mm', $bh.'mm')) }}" style="width: {{ $bw }}mm; height: {{ $bh }}mm;" alt=""></div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endforeach
</body>
</html>
