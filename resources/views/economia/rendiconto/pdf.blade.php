<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Rendiconto per cassa {{ $rendiconto->calendario->etichetta($rendiconto->anno) }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 8px; color: #222; }
        h1 { font-size: 14px; margin: 6px 0 2px; }
        .info { font-size: 9px; color: #555; margin: 0 0 10px; }
        table.prospetto { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.prospetto th, table.prospetto td { border: 1px solid #bbb; padding: 2px 4px; text-align: left; vertical-align: top; }
        table.prospetto thead th { background: #e9ecef; }
        table.prospetto .num { text-align: right; white-space: nowrap; }
        tr.sezione th { background: #f6f6f6; }
        tr.totale td, tr.avanzo td { font-weight: bold; }
        .avviso { border: 1px solid #b02a37; color: #b02a37; padding: 5px; margin-bottom: 8px; }
        .firma { margin-top: 24px; text-align: right; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <h1>{{ $associazione->nome }}</h1>
    <p class="info">
        @if ($associazione->codice_fiscale)C.F. {{ $associazione->codice_fiscale }} — @endif
        {{ $modello === 'E' ? 'Mod. E — Rendiconto per cassa in forma aggregata' : 'Mod. D — Rendiconto per cassa' }},
        esercizio {{ $rendiconto->calendario->etichetta($rendiconto->anno) }}@if (! $rendiconto->calendario->solare()) ({{ $rendiconto->calendario->periodo($rendiconto->anno) }})@endif. Importi in euro.
        @if ($chiusura) Esercizio chiuso il {{ $chiusura->chiuso_il->timezone('Europe/Rome')->format('d/m/Y') }}.@endif
    </p>
    @foreach ([$rendiconto->anno, $rendiconto->anno - 1] as $anno)
        @if (($mancanti = $rendiconto->daClassificare($anno))['numero'] > 0)
            <p class="avviso">
                Bozza incompleta: {{ $mancanti['numero'] === 1 ? '1 movimento del '.$rendiconto->calendario->etichetta($anno).' senza voce non è compreso' : $mancanti['numero'].' movimenti del '.$rendiconto->calendario->etichetta($anno).' senza voce non sono compresi' }}
                (entrate € {{ number_format($mancanti['entrate'], 2, ',', '.') }}, uscite € {{ number_format($mancanti['uscite'], 2, ',', '.') }}).
            </p>
        @endif
    @endforeach
    @include('economia.rendiconto._prospetto', ['classe' => 'prospetto'])
    @if (filled($rendiconto->annotazioni()))
        <p><strong>Annotazioni</strong><br>{!! nl2br(e($rendiconto->annotazioni())) !!}</p>
    @endif
    <p class="firma">Il legale rappresentante ______________________________</p>
</body>
</html>
