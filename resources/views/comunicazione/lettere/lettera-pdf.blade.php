<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ $lettera->oggetto }}</title>
    <style>
        @page { margin: 15mm 20mm; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10pt; color: #222; }
        .pagina { position: relative; }
        .nuova { page-break-before: always; }
        .testata { height: 26mm; }
        .testata .dati { font-size: 8pt; color: #555; }
        .indirizzo { margin-left: 90mm; height: 32mm; line-height: 1.4; }
        .oggetto { font-weight: bold; margin: 6mm 0; }
        .testo { line-height: 1.5; }
    </style>
</head>
<body>
@foreach ($pagine as $pagina)
    <div class="pagina {{ $loop->first ? '' : 'nuova' }}">
        <div class="testata">
            {!! $logoImg !!}
            <div class="dati"><strong>{{ $associazione->nome }}</strong><br>
                {{ collect([$associazione->indirizzo, trim($associazione->cap.' '.$associazione->citta), $associazione->email])->filter()->implode(' — ') }}</div>
        </div>
        <div class="indirizzo">@foreach ($pagina['indirizzo'] as $riga){{ $riga }}@unless ($loop->last)<br>@endunless @endforeach</div>
        <div>{{ $associazione->citta ? $associazione->citta.', ' : '' }}{{ $lettera->created_at?->timezone('Europe/Rome')->format('d/m/Y') }}</div>
        <div class="oggetto">Oggetto: {{ $lettera->oggetto }}</div>
        <div class="testo">{!! $pagina['testo'] !!}</div>
    </div>
@endforeach
</body>
</html>
