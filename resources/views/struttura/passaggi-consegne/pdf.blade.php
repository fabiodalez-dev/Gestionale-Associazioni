<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Passaggio di consegne</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; line-height: 1.4; }
        h1 { font-size: 15px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; }
        tr { page-break-inside: avoid; }
        .firme { margin-top: 30px; }
        .firme td { border: 0; width: 33%; padding: 0 20px 0 0; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong>@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif</p>
    <h1>{{ $passaggio->chiuso() ? 'Verbale di passaggio di consegne' : 'Passaggio di consegne (bozza, non ancora chiuso)' }}</h1>
    <p>
        Chi lascia: <strong>{{ $passaggio->persona }}</strong>{{ $passaggio->incarico ? ', '.$passaggio->incarico : '' }}<br>
        Data del passaggio: {{ $passaggio->data->format('d/m/Y') }}
        @if ($passaggio->chiuso())<br>Lista chiusa il {{ $passaggio->chiuso_il?->timezone('Europe/Rome')->format('d/m/Y H:i') }} da {{ $passaggio->chiuso_da }}@endif
    </p>
    @if ($passaggio->note)<p>{!! nl2br(e($passaggio->note)) !!}</p>@endif
    @foreach (\App\Models\VocePassaggioConsegne::TIPI as $tipo => $nome)
        @continue(! isset($voci[$tipo]))
        <h2>{{ $nome }}</h2>
        <table>
            <thead><tr><th style="width:50%">Che cosa</th><th>Esito</th></tr></thead>
            <tbody>
                @foreach ($voci[$tipo] as $v)
                    <tr>
                        <td>{{ $v->titolo }}@if ($v->dettaglio)<br><small>{{ $v->dettaglio }}</small>@endif</td>
                        <td>{{ $v->esito === 'passata' ? 'Passata a '.$v->passata_a : \App\Models\VocePassaggioConsegne::ESITI[$v->esito] ?? $v->esito }}{{ $v->fatta_il ? ', '.$v->fatta_il->timezone('Europe/Rome')->format('d/m/Y') : '' }}{{ $v->fatta_da ? ' ('.$v->fatta_da.')' : '' }}@if ($v->nota)<br><small>{{ $v->nota }}</small>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach
    @if ($voci->isEmpty())<p>Nessuna voce.</p>@endif
    <table class="firme"><tr>
        <td>Chi lascia<br><br><br>________________________</td>
        <td>Chi riceve<br><br><br>________________________</td>
        <td>Per l'associazione<br><br><br>________________________</td>
    </tr></table>
</body>
</html>
