<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ ucfirst($fattura->etichetta()) }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; }
        h1 { font-size: 15px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .righe th, .righe td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        .righe th { background: #e9ecef; }
        .num { text-align: right !important; white-space: nowrap; }
        .nota { color: #555; font-size: 8px; margin-top: 16px; }
    </style>
</head>
<body>
@php($euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €')
    {!! $logoImg !!}
    <table><tr>
        <td style="width:50%">
            <strong>{{ $associazione->nome }}</strong><br>
            {{ $associazione->indirizzo }}<br>{{ $associazione->cap }} {{ $associazione->citta }} {{ $associazione->provincia }}<br>
            P. IVA {{ $associazione->partita_iva }}@if ($associazione->codice_fiscale)<br>C.F. {{ $associazione->codice_fiscale }}@endif
        </td>
        <td>
            Spett.le<br><strong>{{ $cliente['nome'] ?? '' }}</strong><br>
            @if ($recapiti){{ $cliente['indirizzo'] ?? '' }}<br>{{ $cliente['cap'] ?? '' }} {{ $cliente['comune'] ?? '' }} {{ $cliente['provincia'] ?? '' }}@endif
            @if (filled($cliente['partita_iva'] ?? null))<br>P. IVA {{ $cliente['partita_iva'] }}@endif
            @if ($recapiti && filled($cliente['codice_fiscale'] ?? null))<br>C.F. {{ $cliente['codice_fiscale'] }}@endif
        </td>
    </tr></table>
    <h1>{{ ucfirst($fattura->etichetta()) }} del {{ $fattura->data->format('d/m/Y') }}</h1>
    @if ($fattura->causale)<p>{{ $fattura->causale }}</p>@endif
    <table class="righe">
        <thead><tr><th>Descrizione</th><th class="num">Quantità</th><th class="num">Prezzo</th><th class="num">Totale</th></tr></thead>
        <tbody>
            @foreach ($fattura->righe as $riga)
                <tr><td>{{ $riga['descrizione'] }}</td><td class="num">{{ number_format((float) $riga['quantita'], 2, ',', '.') }}</td><td class="num">{{ $euro($riga['prezzo']) }}</td><td class="num">{{ $euro($riga['totale']) }}</td></tr>
            @endforeach
            <tr><td colspan="3" class="num">Imponibile</td><td class="num">{{ $euro($fattura->imponibile) }}</td></tr>
            <tr><td colspan="3" class="num">{{ \App\Models\Movimento::etichettaTrattamentoIva((float) $fattura->aliquota_iva, $fattura->natura_iva) }}@if ($fattura->riferimento_normativo) ({{ $fattura->riferimento_normativo }})@endif</td><td class="num">{{ $euro($fattura->imposta) }}</td></tr>
            <tr><td colspan="3" class="num"><strong>Totale</strong></td><td class="num"><strong>{{ $euro($fattura->totale) }}</strong></td></tr>
        </tbody>
    </table>
    @if ($fattura->esigibilita === 'S')<p>Scissione dei pagamenti: da versare {{ $euro($fattura->importoDovuto()) }}, l'IVA è a carico dell'ente.</p>@endif
    @if ($fattura->scadenza)<p>Pagamento entro il {{ $fattura->scadenza->format('d/m/Y') }}.</p>@endif
    @if ($associazione->fatturazione()->iban !== '')<p>IBAN {{ $associazione->fatturazione()->iban }}</p>@endif
    @if ($fattura->bollo)<p>Imposta di bollo di 2,00 € assolta in modo virtuale.</p>@endif
    <p class="nota">{{ $fattura->isBozza() ? 'Bozza, documento senza valore fiscale.' : "Copia di cortesia: l'originale è il file XML trasmesso al Sistema di interscambio." }}</p>
</body>
</html>
