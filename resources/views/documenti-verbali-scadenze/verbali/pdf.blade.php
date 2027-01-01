<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ $verbale->titolo }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 12px; color: #222; }
        .header { border-bottom: 3px solid #0D9488; padding-bottom: 10px; margin-bottom: 20px; }
        .header h1 { font-size: 16px; margin: 0 0 4px 0; }
        .header .assoc-info { font-size: 10px; color: #666; }
        @include('documenti-verbali-scadenze.verbali._stili-pdf')
        .copia { position: fixed; bottom: 16px; left: 0; right: 0; font-size: 10px; color: #b02a37; text-align: center; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; font-size: 9px; color: #999; text-align: center; }
        @if ($copiaPer !== null)
            {{-- La scritta sta nel margine, sotto il testo: c'è posto per tre righe. Il piè di pagina resta dov'era --}}
            @page { margin-bottom: 110px; }
            .copia { bottom: -49px; }
            .footer { bottom: -65px; }
        @endif
    </style>
</head>
<body>
    {{-- Primo nel testo: DomPDF ripete su ogni pagina solo ciò che incontra dalla prima --}}
    @if ($copiaPer !== null)
        <div class="copia">{{ $copiaPer }}</div>
    @endif
    <div class="header">
        <h1>{{ $associazione?->nome ?? 'Associazione' }}</h1>
        <div class="assoc-info">
            @if ($associazione?->indirizzo){{ $associazione->indirizzo }}@endif
            @if ($associazione?->citta) — {{ $associazione->cap }} {{ $associazione->citta }} ({{ $associazione->provincia }})@endif
            @if ($associazione?->codice_fiscale) — C.F. {{ $associazione->codice_fiscale }}@elseif ($associazione?->partita_iva) — P.IVA {{ $associazione->partita_iva }}@endif
        </div>
    </div>

    @include('documenti-verbali-scadenze.verbali._corpo-pdf')

    <div class="footer">
        Documento generato il {{ \App\Support\OraItaliana::adesso()->format('d/m/Y H:i') }} — {{ $associazione?->nome ?? config('app.name') }}
    </div>
</body>
</html>
