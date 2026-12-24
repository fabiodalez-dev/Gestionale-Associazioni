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
    <h1>Verbale {{ $m->tipo === Sorte::PESCA ? 'di chiusura della pesca' : "dell'estrazione della {$cosa}" }} «{{ $m->nome }}»</h1>
    <p>Il {{ $m->estrazione_il->format('d/m/Y') }} alle {{ $m->estrazione_il->format('H:i') }}, {{ $m->luogo }}, {{ $m->comune }}, sono presenti per {{ $associazione->nome }} {{ $riga }} e, come incaricato del Sindaco, {{ $m->incaricato ?: $riga }}.</p>
    @if ($m->tipo === Sorte::PESCA)
        <p>Si controlla il numero dei biglietti venduti: {{ $m->biglietti !== null && $m->invenduti !== null ? number_format($m->biglietti - $m->invenduti, 0, ',', '.') : $riga }}. Le operazioni sono chiuse.</p>
    @else
        <p>Prima dell'estrazione si ritirano i registri e {{ $tombola ? 'le cartelle invendute' : 'i biglietti invenduti' }} ({{ $m->invenduti === null ? $riga : number_format($m->invenduti, 0, ',', '.') }}) e si controlla che serie e numeri ({{ $m->serie ?: $riga }}) siano quelli della fattura di acquisto. {{ $tombola ? 'Le cartelle non riconsegnate sono dichiarate nulle' : 'I biglietti non riconsegnati sono dichiarati nulli' }} e il pubblico ne è informato.</p>
        <table>
            <tr><th>N.</th><th>Premio</th><th>Numero vincente</th></tr>
            @forelse ($m->premi ?? [] as $premio)
                <tr><td>{{ $loop->iteration }}</td><td>{{ $premio['descrizione'] }}</td><td>{{ $premio['vincente'] ?? '' }}</td></tr>
            @empty
                <tr><td colspan="3">{{ $riga }}</td></tr>
            @endforelse
        </table>
    @endif
    <p>Una copia va al Prefetto e una all'incaricato del Sindaco.</p>
    <p class="firma">Per l'associazione<br><br>______________________________</p>
    <p class="firma">L'incaricato del Sindaco<br><br>______________________________</p>
</body>
</html>
