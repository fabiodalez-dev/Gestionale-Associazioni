<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ $revisione->nome }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; }
        .header { border-bottom: 3px solid #0D9488; padding-bottom: 10px; margin-bottom: 14px; }
        .header h1 { font-size: 16px; margin: 0 0 4px 0; }
        .muted { color: #777; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 4px 5px; font-size: 9px; text-align: left; vertical-align: top; }
        th { background: #f2f2f2; }
        td.num, th.num { text-align: center; }
        .totali td { font-weight: bold; text-align: center; font-size: 11px; }
        .mancanti { color: #b02a37; font-weight: bold; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $associazione?->nome ?? 'Associazione' }} — {{ $revisione->nome }}</h1>
        <div class="muted">
            Aperta il {{ \App\Support\OraItaliana::di($revisione->created_at)?->format('d/m/Y H:i') }}@if ($revisione->apertaDa) da {{ $revisione->apertaDa->nome }} {{ $revisione->apertaDa->cognome }}@endif.
            @if ($revisione->isAperta())
                Revisione ancora aperta: i dati possono cambiare.
            @else
                Chiusa il {{ \App\Support\OraItaliana::di($revisione->chiusa_at)?->format('d/m/Y H:i') }}@if ($revisione->chiusaDa) da {{ $revisione->chiusaDa->nome }} {{ $revisione->chiusaDa->cognome }}@endif.
                {{ $revisione->esito_mancanti === \App\Models\RevisioneInventario::MANCANTI_SEGNATI_PERSI ? 'I pezzi mancanti sono stati tolti dall\'inventario.' : 'Nessuna modifica all\'inventario per i pezzi mancanti.' }}
            @endif
            @if ($revisione->sede) Sede: {{ $revisione->sede->nome }}.@endif
            @if ($revisione->filtro_categoria) Categoria: {{ $revisione->filtro_categoria }}.@endif
            @if ($revisione->filtroSpazio) Spazio: {{ $revisione->filtroSpazio->nome }}.@endif
            @if ($revisione->filtro_ubicazione) Ubicazione: {{ $revisione->filtro_ubicazione }}.@endif
        </div>
    </div>

    <table class="totali" style="margin-bottom: 12px">
        <tr>
            <th class="num">Attese</th><th class="num">Trovate</th><th class="num">Fuori posto</th><th class="num">In prestito</th><th class="num">Mancanti</th>
        </tr>
        <tr>
            <td>{{ $riepilogo['attese'] }}</td><td>{{ $riepilogo['trovate'] }}</td><td>{{ $riepilogo['fuori_posto'] }}</td><td>{{ $riepilogo['in_prestito'] }}</td><td class="mancanti">{{ $riepilogo['mancanti'] }}</td>
        </tr>
    </table>
    <p class="muted">
        Letture: @foreach ($letturePerEsito as $esito => $numero){{ \App\Http\Controllers\SpaziRisorse\RevisioneInventarioController::etichetta($esito) }} {{ $numero }}@if (! $loop->last) · @endif @endforeach
    </p>

    <table>
        <thead>
            <tr>
                <th style="width: 13%">Codice</th>
                <th style="width: 27%">Nome</th>
                <th style="width: 20%">Spazio / ubicazione</th>
                <th class="num">Attese</th>
                <th class="num">Trovate</th>
                <th class="num">Fuori posto</th>
                <th class="num">In prestito</th>
                <th class="num">Mancanti</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($righe as $riga)
                <tr>
                    <td>{{ $riga->codice_inventario }}</td>
                    <td>{{ $riga->nome }}@if ($riga->categoria) <span class="muted">({{ $riga->categoria }})</span>@endif</td>
                    <td>{{ $riga->spazio_nome ?: $riga->ubicazione }}</td>
                    <td class="num">{{ $riga->attese }}</td>
                    <td class="num">{{ $riga->trovate }}</td>
                    <td class="num">{{ $riga->fuori_posto }}</td>
                    <td class="num">{{ $riga->in_prestito }}</td>
                    <td class="num {{ $riga->mancanti() > 0 ? 'mancanti' : '' }}">{{ $riga->mancanti() }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Nessuna attrezzatura nel perimetro della revisione.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
