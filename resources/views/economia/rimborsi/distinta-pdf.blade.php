<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Nota spese</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; line-height: 1.4; }
        h1 { font-size: 15px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; }
        tr { page-break-inside: avoid; }
        .num { text-align: right; white-space: nowrap; }
        .totale td { font-weight: bold; }
        .firme { margin-top: 30px; }
        .firme td { border: 0; width: 50%; padding: 0 20px 0 0; }
    </style>
</head>
<body>
@php($euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €')
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong>@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif</p>
    <h1>Nota spese del volontario</h1>
    <p>
        Volontario: <strong>{{ $socio?->nome_completo }}</strong>{{ $socio?->numero_socio ? ', socio n. '.$socio->numero_socio : '' }}<br>
        Attività: {{ $rimborso->descrizione }}<br>
        Richiesta del {{ \App\Support\OraItaliana::di($rimborso->created_at)?->format('d/m/Y') }}{{ $rimborso->su_carta ? ', registrata dalla segreteria: la dichiarazione è sul modulo firmato dal volontario' : ', inviata dal volontario dall\'area soci con la dichiarazione degli artt. 46 e 76 D.P.R. 445/2000' }}.
    </p>
    <table>
        <thead><tr><th>Data</th><th>Spesa</th><th>Prova</th><th class="num">Importo</th></tr></thead>
        <tbody>
            @foreach ($rimborso->voci as $voce)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($voce['data'])->format('d/m/Y') }}</td>
                    <td>{{ $voce['descrizione'] }}@if ($conto = \App\Models\RimborsoSpese::conto($voce))<br><small>{{ $conto }}</small>@endif</td>
                    <td>{{ $voce['autocertificata'] ? 'Autocertificazione, D.P.R. 445/2000' : 'Giustificativo' }}</td>
                    <td class="num">{{ $euro($voce['importo']) }}</td>
                </tr>
            @endforeach
            <tr class="totale"><td colspan="3">Totale</td><td class="num">{{ $euro($rimborso->totale) }}</td></tr>
        </tbody>
    </table>
    @foreach (array_unique(array_filter(array_column($rimborso->voci, 'delibera'))) as $delibera)
        <p>Rimborso dei chilometri secondo la delibera: {{ $delibera }}.</p>
    @endforeach
    <h2>Decisione e pagamento</h2>
    <p>
        @switch ($rimborso->stato)
            @case ('richiesto') Da approvare. @break
            @case ('rifiutato') Rifiutata il {{ \App\Support\OraItaliana::di($rimborso->deciso_il)?->format('d/m/Y') }}{{ $rimborso->deciso ? ' da '.$rimborso->deciso->nome_completo : '' }}: {{ $rimborso->motivazione }} @break
            @default Approvata il {{ \App\Support\OraItaliana::di($rimborso->deciso_il)?->format('d/m/Y') }}{{ $rimborso->deciso ? ' da '.$rimborso->deciso->nome_completo : '' }}.
        @endswitch
        @if ($rimborso->stato === 'pagato')<br>Pagata il {{ $rimborso->pagato_il?->format('d/m/Y') }}{{ $metodo ? ', '.mb_strtolower($metodo) : '' }}.@endif
    </p>
    <p>Rimborso delle spese effettivamente sostenute e documentate, art. 17 D.Lgs. 117/2017.</p>
    @if ($rimborso->stato !== 'rifiutato')
        <table class="firme"><tr>
            <td>Il volontario<br><br><br>______________________________</td>
            <td>Per quietanza, somma ricevuta il ____________<br><br><br>______________________________</td>
        </tr></table>
    @endif
</body>
</html>
