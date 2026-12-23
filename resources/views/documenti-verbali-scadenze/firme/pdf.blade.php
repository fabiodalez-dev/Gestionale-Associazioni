<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Firme: {{ $richiesta->titolo }}</title>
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
    <h1>Firme: {{ $richiesta->titolo }}</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ now('Europe/Rome')->format('d/m/Y') }}.</p>
    <p>Impronta SHA-256 del documento: {{ $richiesta->impronta }}</p>
    <table>
        <tr><th>Socio</th><th>Firmatario</th><th>Qualità</th><th>Firmato il (ora italiana)</th><th>Codice ricevuto via</th><th>Indirizzo IP</th><th>Dispositivo</th></tr>
        @foreach ($firme as $f)
            <tr><td>{{ $f->socio?->nome_completo }}</td><td>{{ $f->firmatario }}</td><td>{{ $f->in_qualita_di === 'tutore' ? 'Genitore o tutore' : 'Interessato' }}</td><td>{{ $f->firmato_il?->timezone('Europe/Rome')->format('d/m/Y H:i:s') }}</td><td>{{ $f->canale }}</td><td>{{ $f->ip }}</td><td>{{ $f->user_agent }}</td></tr>
        @endforeach
    </table>
</body>
</html>
