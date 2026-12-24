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
    <h1>Regolamento della {{ $cosa }} «{{ $m->nome }}»</h1>
    <p>1. {{ $associazione->nome }} organizza la {{ $cosa }} per: {{ $m->finalita ?: $riga }}.</p>
    <p>2. @if ($tombola)Ogni cartella costa {{ $m->prezzo === null ? $riga : $euro($m->prezzo) }}.@else Si vendono {{ $m->biglietti === null ? $riga : number_format($m->biglietti, 0, ',', '.') }} biglietti al prezzo di {{ $m->prezzo === null ? $riga : $euro($m->prezzo) }} l'uno.@endif {{ Sorte::TERRITORIO[$m->tipo] }} Serie e numerazione: {{ $m->serie ?: $riga }}.</p>
    <p>3. I premi sono:</p>
    <table>
        <tr><th>N.</th><th>Premio</th><th class="num">Valore</th></tr>
        @forelse ($m->premi ?? [] as $premio)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $premio['descrizione'] }}</td><td class="num">{{ filled($premio['valore'] ?? null) ? $euro($premio['valore']) : '' }}</td></tr>
        @empty
            <tr><td colspan="3">{{ $riga }}</td></tr>
        @endforelse
    </table>
    <p>4. I premi sono esposti in: {{ $m->esposizione ?: $riga }}.</p>
    <p>5. L'estrazione è pubblica e si tiene il {{ $m->estrazione_il->format('d/m/Y') }} alle {{ $m->estrazione_il->format('H:i') }}, {{ $m->luogo }}, {{ $m->comune }}, alla presenza di un incaricato del Sindaco.</p>
    <p>6. I premi si consegnano ai vincitori: {{ $m->consegna ?: $riga }}.</p>
    <p>7. {{ $tombola ? 'Le cartelle non riconsegnate' : 'I biglietti non riconsegnati' }} prima dell'estrazione {{ $tombola ? 'sono dichiarate nulle' : 'sono dichiarati nulli' }}, e il pubblico ne è informato prima di cominciare.</p>
    <p>Data {{ $riga }}</p>
    <p class="firma">Il legale rappresentante<br><br>______________________________</p>
</body>
</html>
