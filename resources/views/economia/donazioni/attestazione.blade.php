<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Donazioni {{ $anno }}</title>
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
    $metodi = \App\Http\Controllers\Economia\DonazioneAdminController::METODI + ['stripe' => 'Carta (Stripe)', 'paypal' => 'PayPal'];
@endphp
    {!! $logoImg !!}
    <h1>{{ $associazione->nome }}</h1>
    <p>{{ trim($associazione->indirizzo.' '.$associazione->cap.' '.$associazione->citta) }}@if ($associazione->codice_fiscale)<br>C.F. {{ $associazione->codice_fiscale }}@endif</p>
    <h2>Donazioni ricevute nel {{ $anno }}</h2>
    <p>Da {{ $donatore['nome'] }}@if ($donatore['codice_fiscale']), C.F. {{ $donatore['codice_fiscale'] }}@endif.</p>
    <table>
        <tr><th>Data</th><th>Metodo</th><th class="num">Importo</th></tr>
        @foreach ($donatore['donazioni'] as $donazione)
            <tr><td>{{ \App\Support\OraItaliana::di($donazione->pagata_at)?->format('d/m/Y') }}</td><td>{{ $metodi[$donazione->gateway] ?? $donazione->gateway }}</td><td class="num">{{ $euro($donazione->importo) }}</td></tr>
        @endforeach
        <tr class="totale"><td colspan="2">Totale con mezzi tracciabili</td><td class="num">{{ $euro($donatore['tracciabile']) }}</td></tr>
        @if ($donatore['contanti'] > 0)<tr><td colspan="2">Contanti, senza diritto a detrazione o deduzione</td><td class="num">{{ $euro($donatore['contanti']) }}</td></tr>@endif
    </table>
    @if ($testo !== '')<p>{!! nl2br(e($testo)) !!}</p>@endif
    <p>Da conservare con la prova del pagamento (estratto conto, ricevuta della carta o del bonifico).</p>
    <p>Data: {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}</p>
    <p style="margin-top: 30px;">Il legale rappresentante<br><br>______________________________</p>
</body>
</html>
