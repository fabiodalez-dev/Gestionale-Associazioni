<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Distinta di gara</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 11px; color: #222; }
        h1 { font-size: 16px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 5px 6px; text-align: left; }
        th { background: #e9ecef; }
        .num { width: 45px; text-align: center; }
        .firma { margin-top: 36px; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <h1>Distinta di gara: {{ $convocazione->titolo }}</h1>
    <p>{{ $associazione->nome }}@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif<br>
        {{ implode(' · ', array_filter([$squadra->nome, $squadra->disciplina, $squadra->categoria])) }}<br>
        {{ $convocazione->inizio->format('d/m/Y H:i') }}{{ $convocazione->luogo ? ', '.$convocazione->luogo : '' }}</p>
    <h2>Atleti</h2>
    <table>
        <tr><th class="num">Maglia</th><th>Cognome e nome</th><th>Nascita</th><th>Tessera</th></tr>
        @forelse ($atleti as $riga)
            <tr><td class="num">{{ $riga['maglia'] }}</td><td>{{ $riga['socio']->cognome }} {{ $riga['socio']->nome }}</td><td>{{ $riga['socio']->data_nascita?->format('d/m/Y') }}</td><td>{{ $riga['tessera']?->numero_tessera }}</td></tr>
        @empty
            <tr><td colspan="4">Nessun atleta ha confermato.</td></tr>
        @endforelse
    </table>
    @if ($staff->isNotEmpty())
        <h2>Staff</h2>
        <table>
            <tr><th>Ruolo</th><th>Cognome e nome</th><th>Tessera</th></tr>
            @foreach ($staff as $riga)<tr><td>{{ $riga['ruolo'] }}</td><td>{{ $riga['socio']->cognome }} {{ $riga['socio']->nome }}</td><td>{{ $riga['tessera']?->numero_tessera }}</td></tr>@endforeach
        </table>
    @endif
    <p class="firma">Firma di chi accompagna la squadra: ______________________________</p>
</body>
</html>
