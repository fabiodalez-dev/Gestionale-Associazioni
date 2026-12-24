<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ $m->nome }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 11px; color: #222; }
        h1 { font-size: 15px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; }
        .firma { margin-top: 40px; text-align: right; }
        .num { text-align: right; white-space: nowrap; }
        .totale td { font-weight: bold; }
    </style>
</head>
<body>
@php
    use App\Models\ManifestazioneSorte as Sorte;
    $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €';
    $riga = '______________________';
    $tombola = $m->tipo === Sorte::TOMBOLA;
    $monopoli ??= false;
    $valorePremi = blank($m->premi) || $m->premiSenzaValore() > 0 ? $riga.' €' : $euro($m->valorePremi());
    $cosa = mb_strtolower(Sorte::TIPI[$m->tipo]);
@endphp
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong><br>{{ implode(', ', array_filter([$associazione->indirizzo, trim($associazione->cap.' '.$associazione->citta), $associazione->codice_fiscale ? 'C.F. '.$associazione->codice_fiscale : null])) }}</p>
    @if ($monopoli)
        <p>All'Agenzia delle Dogane e dei Monopoli, Ufficio dei Monopoli competente per {{ $m->comune }}</p>
    @else
        <p>Al Prefetto di {{ $riga }}<br>Al Sindaco del Comune di {{ $m->comune }}</p>
    @endif
    <h1>Comunicazione di {{ $cosa }}</h1>
    <p>({{ $monopoli ? 'art. 39 comma 13-quinquies del DL 30 settembre 2003, n. 269, per il nulla osta' : 'art. 14 del DPR 26 ottobre 2001, n. 430' }})</p>
    <p>{{ $riga }}, legale rappresentante di {{ $associazione->nome }}, ente senza fini di lucro, comunica che l'ente organizza una {{ $m->tipo === Sorte::PESCA ? 'pesca o banco di beneficenza' : $cosa }} «{{ $m->nome }}», necessaria per far fronte alle proprie esigenze finanziarie.</p>
    <table>
        <tr><th>{{ $m->tipo === Sorte::PESCA ? 'Data e ora' : 'Estrazione' }}</th><td>{{ $m->estrazione_il->format('d/m/Y H:i') }}, {{ $m->luogo }}, {{ $m->comune }}</td></tr>
        <tr><th>Finalità</th><td>{{ $m->finalita ?: $riga }}</td></tr>
        <tr><th>{{ $tombola ? 'Prezzo di ogni cartella' : 'Biglietti da emettere e prezzo' }}</th><td>{{ $tombola ? '' : ($m->biglietti === null ? $riga : number_format($m->biglietti, 0, ',', '.')).' biglietti, ' }}{{ $m->prezzo === null ? $riga : $euro($m->prezzo) }}</td></tr>
        @if ($tombola)<tr><th>Valore dei premi</th><td>{{ $valorePremi }}</td></tr>@endif
        <tr><th>Vendita</th><td>{{ Sorte::TERRITORIO[$m->tipo] }}</td></tr>
    </table>
    @if ($m->tipo !== Sorte::PESCA)
        <p>Si allega{{ $tombola ? 'no il regolamento e la documentazione della cauzione di '.$valorePremi.' a favore del Comune di '.$m->comune.', valida almeno fino al '.$m->estrazione_il->copy()->addMonthsNoOverflow(Sorte::MESI_CAUZIONE)->format('d/m/Y').'.' : ' il regolamento.' }}</p>
    @endif
    @if ($monopoli)
        <p>La comunicazione a Prefetto e Sindaco sarà mandata dopo questa, nei termini dell'art. 14 del DPR 430/2001.</p>
    @else
        <p>Si chiede al Sindaco di nominare un incaricato che assista {{ $m->tipo === Sorte::PESCA ? 'alla chiusura delle operazioni' : 'all\'estrazione' }}.</p>
    @endif
    <p>Data {{ $riga }}</p>
    <p class="firma">Il legale rappresentante<br><br>______________________________</p>
</body>
</html>
