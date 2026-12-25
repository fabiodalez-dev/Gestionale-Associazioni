<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Attestato di partecipazione</title>
    <style>
        @page { margin: 36px 50px; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 13px; color: #222; }
        .pagina { text-align: center; }
        .pagina + .pagina { page-break-before: always; }
        .associazione { font-size: 16px; font-weight: bold; margin: 6px 0 2px; }
        .dati { font-size: 10px; color: #666; padding-bottom: 10px; border-bottom: 3px solid #0D9488; }
        h1 { font-size: 24px; margin: 22px 0 16px; }
        .nome { font-size: 22px; font-weight: bold; margin: 10px 0 2px; }
        .cf { font-size: 11px; color: #555; }
        .titolo { font-size: 17px; font-weight: bold; margin: 6px 0; }
        .testo { font-size: 12px; line-height: 1.5; margin: 12px 40px 0; }
        table.piede { width: 100%; margin-top: 26px; border-collapse: collapse; }
        table.piede td { vertical-align: bottom; font-size: 10px; text-align: left; }
        .codice { font-family: DejaVu Sans Mono, monospace; font-size: 13px; font-weight: bold; letter-spacing: 1px; }
        table.piede td.firma { width: 260px; text-align: center; font-size: 11px; }
        .linea { border-top: 1px solid #333; margin-top: 44px; padding-top: 4px; }
    </style>
</head>
<body>
@foreach ($pagine as $pagina)
    <div class="pagina">
        {!! $logoImg !!}
        <div class="associazione">{{ $associazione->nome }}</div>
        <div class="dati">
            @if ($associazione->indirizzo){{ $associazione->indirizzo }}@endif
            @if ($associazione->citta) — {{ $associazione->cap }} {{ $associazione->citta }} ({{ $associazione->provincia }})@endif
            @if ($associazione->codice_fiscale) — C.F. {{ $associazione->codice_fiscale }}@endif
        </div>
        <h1>Attestato di partecipazione</h1>
        <div>Si attesta che</div>
        <div class="nome">{{ $pagina['socio']->nome_completo }}</div>
        @if ($pagina['socio']->codice_fiscale)<div class="cf">C.F. {{ $pagina['socio']->codice_fiscale }}</div>@endif
        <div style="margin-top: 10px;">ha partecipato a</div>
        <div class="titolo">{{ $pagina['attestato']->titolo }}</div>
        <div>{{ $pagina['attestato']->periodo() }}@if ($pagina['attestato']->ore !== null), per {{ rtrim(rtrim(number_format((float) $pagina['attestato']->ore, 2, ',', '.'), '0'), ',') }} ore @endif</div>
        @if ($pagina['attestato']->testo)<div class="testo">{!! nl2br(e($pagina['attestato']->testo)) !!}</div>@endif
        <table class="piede"><tr>
            <td style="width: 120px;"><img src="{{ $pagina['qr'] }}" style="width: 80px; height: 80px;" alt=""></td>
            <td>
                Codice di verifica: <span class="codice">{{ $pagina['codice'] }}</span><br>
                Per controllare l'attestato inquadra il QR oppure apri<br>{{ $pagina['url'] }}<br><br>
                Rilasciato il {{ $pagina['attestato']->created_at->timezone('Europe/Rome')->format('d/m/Y') }}
            </td>
            <td class="firma">{{ $pagina['attestato']->ruolo_firmatario ?: 'Per l\'associazione' }}<div class="linea">{{ $pagina['attestato']->firmatario }}</div></td>
        </tr></table>
    </div>
@endforeach
</body>
</html>
