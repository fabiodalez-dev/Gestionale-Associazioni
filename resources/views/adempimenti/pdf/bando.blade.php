<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Rendiconto: {{ $bando->titolo }}</title>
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
    <h1>Rendiconto: {{ $bando->titolo }}</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif. Stampato il {{ \App\Support\OraItaliana::oggi()->format('d/m/Y') }}.</p>
    @php($euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €')
    <p>Ente: {{ $bando->ente }}. @if ($bando->spese_dal)Spese dal {{ $bando->spese_dal->format('d/m/Y') }} al {{ $bando->spese_al?->format('d/m/Y') }}.@endif @if ($bando->importo_assegnato !== null)Contributo assegnato: {{ $euro($bando->importo_assegnato) }}.@endif</p>
    <table>
        <tr><th>Voce</th><th>Previsto</th><th>Speso</th></tr>
        @foreach ($voci as $riga)
            <tr><td>{{ $riga['voce'] }}</td><td>{{ $euro($riga['previsto']) }}</td><td>{{ $euro($riga['speso']) }}</td></tr>
        @endforeach
        <tr><th>Totale</th><th>{{ $euro(array_sum(array_column($voci, 'previsto'))) }}</th><th>{{ $euro(array_sum(array_column($voci, 'speso'))) }}</th></tr>
    </table>
    @if (($volontari['valore'] ?? 0) > 0)<p>Lavoro dei volontari sul progetto nel periodo ammesso: {{ rtrim(rtrim(number_format($volontari['ore'], 2, ',', '.'), '0'), ',') }} ore di iscritti nel registro, per un valore di {{ $euro($volontari['valore']) }}. Non è compreso nel totale.</p>@endif
    @if ($avvisi !== [])
        <h2>Da sistemare prima dell'invio</h2>
        <ul>@foreach ($avvisi as $avviso)<li>{{ $avviso }}</li>@endforeach</ul>
    @endif
    <h2>Elenco delle spese</h2>
    <table>
        <tr><th>N.</th><th>Voce</th><th>Data</th><th>Descrizione</th><th>Pagamento</th><th>Importo</th></tr>
        @foreach ($spese as $numero => $spesa)
            <tr><td>{{ $numero }}</td><td>{{ $spesa->voce }}</td><td>{{ $spesa->movimento?->data->format('d/m/Y') }}</td><td>{{ $spesa->movimento?->descrizione }}</td><td>{{ $spesa->movimento?->metodo }}</td><td>{{ $euro($spesa->importo) }}</td></tr>
        @endforeach
    </table>
</body>
</html>
