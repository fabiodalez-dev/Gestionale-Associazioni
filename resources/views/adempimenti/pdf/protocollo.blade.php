<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Protocollo {{ $anno }}</title>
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
    <h1>{{ isset($archivio) ? 'Registro di protocollo' : 'Protocollo' }} {{ $anno }}</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}.</p>
    @isset($archivio)@include('registro._codice-archivio')@endisset
    <table>
        <tr><th>N.</th><th>Registrato il</th><th>Data documento</th><th>Verso</th><th>Mezzo</th><th>Mittente o destinatario</th><th>Oggetto</th><th>Riferimento</th></tr>
        @foreach ($registrazioni as $r)
            <tr><td>{{ $r->numero_completo }}</td><td>{{ \App\Support\OraItaliana::di($r->created_at)?->format('d/m/Y') }}</td><td>{{ $r->data->format('d/m/Y') }}</td><td>{{ \App\Models\RegistrazioneProtocollo::VERSI[$r->verso] ?? '' }}</td><td>{{ \App\Models\RegistrazioneProtocollo::MEZZI[$r->mezzo] ?? '' }}</td><td>{{ $r->corrispondente }}</td><td>{{ $r->oggetto }}@if ($r->annullata_il) (annullata il {{ \App\Support\OraItaliana::di($r->annullata_il)?->format('d/m/Y') }}: {{ $r->motivo_annullo }})@endif @if ($r->precedente) (segue {{ $r->precedente->numero_completo }})@endif</td><td>{{ $r->riferimento }}</td></tr>
        @endforeach
    </table>
</body>
</html>
