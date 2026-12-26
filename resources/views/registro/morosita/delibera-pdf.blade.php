<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Bozza di delibera</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 11px; color: #222; line-height: 1.5; }
        h1 { font-size: 15px; margin: 12px 0; }
        table { width: 100%; border-collapse: collapse; margin: 10px 0; }
        th, td { border: 1px solid #ccc; padding: 4px 6px; font-size: 10px; text-align: left; }
        th { background: #f2f2f2; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong>@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif</p>
    <h1>Bozza di delibera n. ______ del ____________</h1>
    <p>Oggetto: decadenza da socio per mancato pagamento della quota associativa.</p>
    <p>Il consiglio direttivo,</p>
    <p>visto {{ $regole->articolo !== '' ? 'l\''.$regole->articolo : 'l\'art. ____' }} dello statuto;<br>
        considerato che ai soci elencati sono stati mandati i solleciti e poi il preavviso con il termine per pagare, indicati nella tabella;<br>
        preso atto che al {{ now('Europe/Rome')->format('d/m/Y') }} le quote non risultano pagate,</p>
    <p>delibera la decadenza da socio, con decorrenza dal ____________, di:</p>
    <table>
        <thead><tr><th>N. socio</th><th>Socio</th><th>Quote non pagate</th><th>Preavviso</th><th>Termine</th></tr></thead>
        <tbody>
            @foreach ($perSocio as $quote)
                <tr>
                    <td>{{ $quote->first()->socio?->numero_socio }}</td><td>{{ $quote->first()->socio?->nome_completo }}</td>
                    <td>{{ $quote->map(fn ($q) => $q->annoScritto().': '.number_format((float) $q->importo, 2, ',', '.').' €')->implode('; ') }}</td>
                    <td>{{ $quote->first()->preavviso_decadenza_il?->format('d/m/Y') }}</td><td>{{ $quote->first()->preavviso_decadenza_entro?->format('d/m/Y') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p>Voti favorevoli ____ contrari ____ astenuti ____</p>
    <p style="margin-top: 40px;">Il presidente ______________________ &nbsp;&nbsp;&nbsp; Il segretario ______________________</p>
</body>
</html>
