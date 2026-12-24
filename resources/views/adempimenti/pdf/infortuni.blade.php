<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Registro degli infortuni {{ $anno }}</title>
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
    <h1>Registro degli infortuni {{ $anno }}</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ now('Europe/Rome')->format('d/m/Y') }}. Documento riservato: contiene dati sulla salute.</p>
    <table>
        <tr><th>N.</th><th>Quando</th><th>Persona</th><th>Luogo e attività</th><th>Che cosa è successo</th><th>Lesioni o danni</th><th>Assicurazione</th><th>Stato</th></tr>
        @forelse ($sinistri as $s)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $s->accaduto_il->format('d/m/Y H:i') }}</td><td>{{ $s->dati['persona'] ?? '' }}<br>{{ \App\Models\Sinistro::RUOLI[$s->dati['ruolo'] ?? ''] ?? '' }}</td><td>{{ implode(', ', array_filter([$s->dati['luogo'] ?? null, $s->dati['attivita'] ?? null])) }}</td><td>{{ $s->dati['descrizione'] ?? '' }}</td><td>{{ $s->dati['lesioni'] ?? '' }}</td><td>{{ $s->assicurazione() }}</td><td>{{ $s->stato() }}@if ($s->denunciato_il) (denuncia del {{ $s->denunciato_il->format('d/m/Y') }})@endif</td></tr>
        @empty
            <tr><td colspan="8">Nessun infortunio.</td></tr>
        @endforelse
    </table>
</body>
</html>
