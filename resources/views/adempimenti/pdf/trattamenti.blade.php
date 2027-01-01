<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Registro delle attività di trattamento</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 9px; color: #222; }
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
    {!! $logoImg !!}
    <h1>Registro delle attività di trattamento</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}.</p>
    <p>Titolare: {{ $associazione->nome }}{{ $associazione->email ? ', '.$associazione->email : '' }}.</p>
    <table>
        <tr><th>Trattamento e finalità</th><th>Base giuridica</th><th>Interessati</th><th>Dati</th><th>Destinatari</th><th>Trasferimenti</th><th>Conservazione</th><th>Misure</th></tr>
        @foreach ($trattamenti as $t)
            <tr><td><strong>{{ $t->nome }}</strong><br>{{ $t->finalita }}</td><td>{{ $t->base_giuridica }}</td><td>{{ $t->interessati }}</td><td>{{ $t->dati }}</td><td>{{ $t->destinatari }}</td><td>{{ $t->trasferimenti ?: 'Nessuno' }}</td><td>{{ $t->conservazione }}</td><td>{{ $t->misure }}</td></tr>
        @endforeach
    </table>
</body>
</html>
