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
    $cosa = mb_strtolower(Sorte::TIPI[$m->tipo]);
@endphp
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong><br>{{ implode(', ', array_filter([$associazione->indirizzo, trim($associazione->cap.' '.$associazione->citta), $associazione->codice_fiscale ? 'C.F. '.$associazione->codice_fiscale : null])) }}</p>
    <h1>{{ Sorte::TIPI[$m->tipo] }} «{{ $m->nome }}»</h1>
    <p>Estrazione pubblica il {{ $m->estrazione_il->format('d/m/Y') }} alle {{ $m->estrazione_il->format('H:i') }}, {{ $m->luogo }}, {{ $m->comune }}.</p>
    <p>Il ricavato serve per: {{ $m->finalita ?: $riga }}.</p>
    <p>{{ $tombola ? 'Cartelle' : 'Biglietti' }} in vendita: {{ $m->serie ?: $riga }}. Prezzo {{ $m->prezzo === null ? $riga : $euro($m->prezzo) }}. {{ Sorte::TERRITORIO[$m->tipo] }}</p>
    <h2>Premi</h2>
    <ol>@foreach ($m->premi ?? [] as $premio)<li>{{ $premio['descrizione'] }}</li>@endforeach</ol>
    <p>Comunicazione a Prefetto e Sindaco {{ $m->comunicata_il ? 'del '.$m->comunicata_il->format('d/m/Y') : 'del '.$riga }}.</p>
    <p>Da esporre in tutti i comuni in cui si vendono {{ $tombola ? 'le cartelle' : 'i biglietti' }}.</p>
</body>
</html>
