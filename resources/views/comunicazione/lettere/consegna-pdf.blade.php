<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Elenco per la consegna a mano</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 9pt; }
        h1 { font-size: 13pt; margin: 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 6mm; }
        th, td { border: 1px solid #999; padding: 2mm; text-align: left; }
        tr { page-break-inside: avoid; }
        .firma { width: 45mm; } .data { width: 25mm; }
    </style>
</head>
<body>
    <h1>{{ $associazione->nome }}</h1>
    <p>Consegna a mano: {{ $lettera->oggetto }} ({{ $lettera->created_at?->timezone('Europe/Rome')->format('d/m/Y') }})</p>
    <table>
        <thead><tr><th>Socio</th><th>Indirizzo</th><th class="data">Data</th><th class="firma">Firma</th></tr></thead>
        <tbody>
        @foreach ($destinatari as $d)
            <tr><td>{{ $d->socio?->cognome }} {{ $d->socio?->nome }}</td><td>{{ $d->socio ? implode(', ', array_slice(\App\Services\Lettere\LettereService::indirizzo($d->socio), 1)) : '' }}</td><td></td><td></td></tr>
        @endforeach
        </tbody>
    </table>
</body>
</html>
