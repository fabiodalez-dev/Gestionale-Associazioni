<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Cinque per mille {{ $contributo->anno_finanziario }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 9px; color: #222; }
        h1 { font-size: 14px; margin: 6px 0 2px; }
        h2 { font-size: 11px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 3px 5px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; }
        .num { text-align: right; white-space: nowrap; }
        .totale td { font-weight: bold; }
        .avviso { border: 1px solid #b02a37; color: #b02a37; padding: 5px; }
        .nota { color: #555; font-size: 8px; }
    </style>
</head>
<body>
@php
    use App\Models\ContributoCinquePerMille;
    $euro = fn ($valore) => number_format((float) $valore, 2, ',', '.');
    $modelli = [['Dati per il modello A', false]];
    if ((float) $contributo->accantonamento > 0) {
        $modelli[] = ["Dati per il modello B (accantonamento)", true];
    }
@endphp
    {!! $logoImg !!}
    <h1>{{ $associazione->nome }}</h1>
    <p>
        @if ($associazione->codice_fiscale)C.F. {{ $associazione->codice_fiscale }}<br>@endif
        Cinque per mille, anno finanziario {{ $contributo->anno_finanziario }}: {{ $euro($contributo->importo) }} euro
        percepiti il {{ $contributo->data_percezione->format('d/m/Y') }}.
    </p>
    <p class="nota">Prospetto interno: {{ $contributo->vaTrasmesso() ? 'da 20.000 euro in su il rendiconto si compila solo sulla piattaforma del Ministero del lavoro.' : 'il rendiconto si redige solo sui modelli del Ministero del lavoro.' }}</p>
    @if ($avvisi !== [])
        <div class="avviso"><strong>Bozza da completare</strong><br>@foreach ($avvisi as $avviso){{ $avviso }}<br>@endforeach</div>
    @endif

    @foreach ($modelli as [$titolo, $daAccantonamento])
        @php $voci = $rendiconto->perMacrovoce($daAccantonamento); @endphp
        <h2>{{ $titolo }}</h2>
        <table>
            @foreach (ContributoCinquePerMille::MACROVOCI as $codice => $voce)
                <tr><td>{{ $codice }}. {{ $voce }}</td><td class="num">{{ $euro($voci[$codice]) }}</td></tr>
            @endforeach
            @unless ($daAccantonamento)
                <tr><td>5. Accantonamento</td><td class="num">{{ $euro($contributo->accantonamento) }}</td></tr>
            @endunless
            <tr class="totale"><td>Totale</td><td class="num">{{ $euro($daAccantonamento ? array_sum($voci) : $rendiconto->totale()) }}</td></tr>
        </table>
    @endforeach

    @if (filled($contributo->finalita_accantonamento) || filled($contributo->delibera))
        <h2>Accantonamento</h2>
        <p>{{ $contributo->delibera }}<br>{!! nl2br(e($contributo->finalita_accantonamento)) !!}</p>
    @endif
    @if (filled($contributo->relazione))
        <h2>Relazione illustrativa</h2>
        <p>{!! nl2br(e($contributo->relazione)) !!}</p>
    @endif

    <h2>Elenco dei giustificativi (non va pubblicato)</h2>
    <table>
        <thead><tr><th>Voce</th><th>Pagata il</th><th>Giustificativo</th><th class="num">Importo imputato</th></tr></thead>
        <tbody>
            @foreach ($rendiconto->spese as $spesa)
                <tr>
                    <td>{{ $spesa->macrovoce }}{{ $spesa->da_accantonamento ? ' (mod. B)' : '' }}</td>
                    <td>{{ $spesa->movimento?->data?->format('d/m/Y') }}</td>
                    <td>{{ $spesa->descrizione ?: $spesa->movimento?->descrizione }}</td>
                    <td class="num">{{ $euro($spesa->importo) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
