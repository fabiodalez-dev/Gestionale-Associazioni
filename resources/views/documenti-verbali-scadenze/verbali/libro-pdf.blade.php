<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Libro dei verbali: {{ $organo }} {{ $anno }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        @page { margin: 40px 40px 60px; }
        body { font-size: 12px; color: #222; }
        h1 { font-size: 20px; margin: 16px 0 6px; }
        @include('documenti-verbali-scadenze.verbali._stili-pdf')
        table.indice { width: 100%; border-collapse: collapse; margin-top: 12px; }
        table.indice th, table.indice td { border-bottom: 1px solid #ccc; padding: 4px; font-size: 10px; text-align: left; vertical-align: top; }
        table.indice tr { page-break-inside: avoid; }
        .verbale { page-break-before: always; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <h1>Libro dei verbali</h1>
    <p>
        <strong>{{ $associazione->nome }}</strong>@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif<br>
        {{ $organo }}, anno {{ $anno }}. {{ $verbali->count() }} {{ $verbali->count() === 1 ? 'verbale' : 'verbali' }}, stampato il {{ now('Europe/Rome')->format('d/m/Y') }}.
    </p>
    <h2>Indice</h2>
    <table class="indice">
        <thead><tr><th style="width: 45px;">N.</th><th style="width: 65px;">Data</th><th>Titolo</th><th style="width: 150px;">Stato</th><th style="width: 45px; text-align: right;">Pagina</th></tr></thead>
        <tbody>
            @foreach ($verbali as $verbale)
                <tr>
                    <td>{{ $verbale->numero_completo ?? '—' }}</td>
                    <td>{{ $verbale->data_riunione->format('d/m/Y') }}</td>
                    <td>{{ $verbale->titolo }}</td>
                    <td>{{ $verbale->approvato ? 'Approvato' : 'Non approvato' }}{{ $verbale->firmatari->isEmpty() ? '' : ($daFirmare[$verbale->id] === 0 ? ', firmato da tutti' : ', firme mancanti: '.$daFirmare[$verbale->id]) }}</td>
                    <td data-indice="{{ $verbale->id }}"></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p style="font-size: 9px;">La numerazione dei verbali è unica per tutti gli organi: un numero che manca può essere di un altro organo. Gli allegati sono elencati, non riportati.</p>

    @foreach ($verbali as $verbale)
        <div class="verbale" data-inizio="{{ $verbale->id }}">
            @include('documenti-verbali-scadenze.verbali._corpo-pdf', $dettagli[$verbale->id])
        </div>
    @endforeach
</body>
</html>
