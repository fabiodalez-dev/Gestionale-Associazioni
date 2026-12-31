<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Foglio accompagnatore — {{ $evento->titolo }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #222; margin: 20px; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 16px 0 6px; }
        .meta { color: #444; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { border: 1px solid #999; padding: 5px 6px; text-align: left; vertical-align: middle; }
        th { background: #eee; font-size: 9px; }
        .n { width: 26px; text-align: center; }
        .note { width: 24%; }
        .footer { margin-top: 14px; color: #555; font-size: 9px; }
    </style>
</head>
<body>
    <h1>Foglio accompagnatore</h1>
    <div class="meta">
        <strong>{{ $evento->associazione?->nome }}</strong><br>
        <strong>{{ $evento->titolo }}</strong>, {{ $evento->data_evento->format('d/m/Y \o\r\e H:i') }}
        @if (filled($evento->luogo))<br>Ritrovo: {{ $evento->luogo }}@endif
        @if ($evento->coordinate() !== null)<br>Coordinate: {{ $evento->coordinate() }}@endif
        @if ($foglio['posizioni'] !== null)<br>{{ collect($foglio['posizioni'])->map(fn ($n, $nome) => $nome.': '.$n)->join(' · ') }}@endif
        @foreach ($evento->vociSchedaUscita() as $etichetta => $testo)<br>{{ $etichetta }}: {!! nl2br(e($testo)) !!}@endforeach
    </div>
    @foreach (['confermati' => 'Confermati', 'da_saldare' => 'Acconto versato, manca il saldo'] as $gruppo => $titolo)
        @continue($foglio[$gruppo] === [] && $gruppo === 'da_saldare')
        <h2>{{ $titolo }} ({{ count($foglio[$gruppo]) }})</h2>
        <table>
            <thead><tr><th class="n">N.</th><th>Cognome e nome</th><th>Tariffa</th>@if ($foglio['posizioni'] !== null)<th>Posizione</th>@endif <th>Telefono di riferimento</th>@if ($conNascita)<th>Nascita</th>@endif @if ($conCf)<th>Codice fiscale</th>@endif @if ($conEmergenza)<th>Contatto di emergenza</th>@endif<th class="note">Presente / note</th></tr></thead>
            <tbody>
                @forelse ($foglio[$gruppo] as $riga)
                    <tr><td class="n">{{ $loop->iteration }}</td><td>{{ $riga['nome'] }}</td><td>{{ $riga['tariffa'] }}</td>@if ($foglio['posizioni'] !== null)<td>{{ $riga['posizione'] }}</td>@endif <td>{{ $riga['telefono'] }}</td>@if ($conNascita)<td>{{ $riga['nascita'] }}</td>@endif @if ($conCf)<td>{{ $riga['cf'] }}</td>@endif @if ($conEmergenza)<td>{{ $riga['emergenza'] ?? 'non indicato' }}</td>@endif<td class="note"></td></tr>
                @empty
                    <tr><td colspan="{{ 5 + (int) ($foglio['posizioni'] !== null) + (int) $conNascita + (int) $conCf + (int) $conEmergenza }}">Nessuno, per ora.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach
    @isset($auto)
        <h2>Passaggi in auto ({{ count($auto['equipaggi']) }})</h2>
        <table>
            <thead><tr><th>Chi guida</th><th>Partenza</th><th>A bordo</th><th class="n">Posti</th></tr></thead>
            <tbody>
                @forelse ($auto['equipaggi'] as ['passaggio' => $p, 'aBordo' => $aBordo])
                    <tr><td>{{ $auto['nomi']->has($p->socio_id) ? $p->guida() : 'Un\'auto di un\'altra sede' }}</td><td>{{ $auto['nomi']->has($p->socio_id) ? $p->partenza : '' }}</td><td>{{ $aBordo->map(fn ($o) => $auto['nomi'][$o->socio_id] ?? 'altra sede')->join(', ') ?: 'Nessuno' }}</td><td class="n">{{ $aBordo->count() }}/{{ $p->posti }}</td></tr>
                @empty
                    <tr><td colspan="4">Nessuna auto, per ora.</td></tr>
                @endforelse
            </tbody>
        </table>
        @php($noti = $auto['aPiedi']->map(fn ($id) => $auto['nomi'][$id] ?? null)->filter()->sort())
        <p><strong>Soci senza passaggio: {{ $auto['aPiedi']->count() }}</strong>{{ $noti->isNotEmpty() ? ' – '.$noti->join(', ') : '' }}. Gli esterni e gli accompagnatori non sono contati: chiedi a loro.</p>
    @endisset
    <div class="footer">
        @if ($foglio['in_sospeso'] > 0)Non in elenco: {{ $foglio['in_sospeso'] }} {{ $foglio['in_sospeso'] === 1 ? 'posto' : 'posti' }} da pagare o da approvare.@endif
        @if ($foglio['lista_attesa'] > 0)In lista d'attesa: {{ $foglio['lista_attesa'] }}.@endif
        Stampato il {{ now()->timezone('Europe/Rome')->format('d/m/Y H:i') }}. Contiene dati personali: dopo l'uscita va riconsegnato o distrutto.
    </div>
</body>
</html>
