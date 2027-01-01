<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Registro dei volontari</title>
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
    <h1>Registro dei volontari</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}.</p>
    @isset($archivio)@include('registro._codice-archivio')@endisset
    @foreach (\App\Models\VolontarioRegistro::SEZIONI as $sezione => $nome)
        <h2>{{ $nome }}</h2>
        <table>
            <tr><th>N.</th><th>Cognome e nome</th><th>Codice fiscale</th><th>Nascita</th><th>Residenza o domicilio</th><th>Inizio</th><th>Fine</th></tr>
            @foreach ($volontari->where('sezione', $sezione) as $v)
                <tr><td>{{ $v->numero }}</td><td>{{ $v->nome_completo }}</td><td>{{ $v->codice_fiscale }}</td><td>{{ trim($v->nato_a.' '.$v->nato_il?->format('d/m/Y')) }}</td><td>{{ $v->residenza }}</td><td>{{ $v->iniziato_il->format('d/m/Y') }}</td><td>{{ $v->cessato_il?->format('d/m/Y') }}</td></tr>
            @endforeach
        </table>
    @endforeach
</body>
</html>
