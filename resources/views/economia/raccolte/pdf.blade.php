<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Rendiconto della raccolta fondi</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; }
        h1 { font-size: 15px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; }
        .num { text-align: right; white-space: nowrap; }
        .totale td { font-weight: bold; }
    </style>
</head>
<body>
@php
    $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €';
    $totali = ['entrata' => (float) $movimenti->where('tipo', 'entrata')->sum('importo'), 'uscita' => (float) $movimenti->where('tipo', 'uscita')->sum('importo')];
@endphp
    {!! $logoImg !!}
    <h1>{{ $associazione->nome }}</h1>
    @if ($associazione->codice_fiscale)<p>C.F. {{ $associazione->codice_fiscale }}</p>@endif
    <h2>Rendiconto della raccolta pubblica di fondi «{{ $raccolta->nome }}»</h2>
    <p>Dal {{ $raccolta->dal->format('d/m/Y') }} al {{ $raccolta->al->format('d/m/Y') }}{{ $raccolta->luogo ? ', '.$raccolta->luogo : '' }} (artt. 48, comma 3, e 87, comma 6, D.Lgs. 117/2017)</p>
    @foreach (['entrata' => 'Entrate', 'uscita' => 'Uscite'] as $tipo => $titolo)
        <h2>{{ $titolo }}</h2>
        <table>
            <tr><th>Data</th><th>Descrizione</th><th class="num">Importo</th></tr>
            @foreach ($movimenti->where('tipo', $tipo) as $movimento)
                <tr><td>{{ $movimento->data->format('d/m/Y') }}</td><td>{{ $movimento->descrizione }}</td><td class="num">{{ $euro($movimento->importo) }}</td></tr>
            @endforeach
            <tr class="totale"><td colspan="2">Totale</td><td class="num">{{ $euro($totali[$tipo]) }}</td></tr>
        </table>
    @endforeach
    <p><strong>Ricavato: {{ $euro($totali['entrata'] - $totali['uscita']) }}</strong></p>
    @if (filled($raccolta->relazione))<h2>Relazione illustrativa</h2><p>{!! nl2br(e($raccolta->relazione)) !!}</p>@endif
    <p style="margin-top: 30px;">Il legale rappresentante<br><br>______________________________</p>
</body>
</html>
