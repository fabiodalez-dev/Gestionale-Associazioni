<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Denuncia di sinistro</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 11px; color: #222; }
        h1 { font-size: 15px; margin: 8px 0 4px; }
        h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #e9ecef; width: 28%; }
        .firma { margin-top: 40px; text-align: right; }
        .num { text-align: right; white-space: nowrap; }
        .totale td { font-weight: bold; }
    </style>
</head>
<body>
    {!! $logoImg !!}
    <h1>Denuncia di sinistro</h1>
    <p>{{ implode(', ', array_filter([$associazione->nome, $associazione->codice_fiscale ? 'C.F. '.$associazione->codice_fiscale : null, $associazione->indirizzo])) }}</p>
    @if ($sinistro->assicurazione())<p>Spettabile {{ $sinistro->assicurazione() }}</p>@endif
    @if ($sinistro->protocolloValido() !== null)<p>Protocollo {{ $sinistro->protocollo->numero_completo }}</p>@endif
    <table>
        <tr><th>Data e ora del fatto</th><td>{{ $sinistro->accaduto_il->format('d/m/Y H:i') }}</td></tr>
        @foreach (['persona', 'ruolo', 'nato_il', 'recapito', 'luogo', 'attivita', 'descrizione', 'lesioni', 'soccorsi', 'testimoni', 'pratica'] as $campo)
            @if (filled($sinistro->dati[$campo] ?? null))
                <tr><th>{{ \App\Models\Sinistro::CAMPI[$campo] }}</th><td>{!! nl2br(e(match ($campo) { 'ruolo' => \App\Models\Sinistro::RUOLI[$sinistro->dati[$campo]] ?? '', 'nato_il' => \Illuminate\Support\Carbon::parse($sinistro->dati[$campo])->format('d/m/Y'), default => $sinistro->dati[$campo] })) !!}</td></tr>
            @endif
        @endforeach
    </table>
    <p>Data {{ now('Europe/Rome')->format('d/m/Y') }}</p>
    <p class="firma">Firma del legale rappresentante<br><br>______________________________</p>
</body>
</html>
