@php
    // Campi scelti (#207); le larghezze di partenza sommano a 100 e si ricalcolano su quelli rimasti
    $campi ??= \App\Services\Registro\CampiLibroSoci::tutti();
    // La copia archiviata è il libro intero: gli indirizzi mancano di proposito, e lo dice (#384)
    $titolo = isset($archivio) ? 'Libro soci' : $campi->titolo(pdf: true);
    $colonnaCessazione = $campi->ha('cessazione') || $campi->ha('motivo_cessazione');
    $larghezze = array_filter([
        'N.' => 5,
        'Socio' => 17,
        'Codice fiscale' => $campi->ha('codice_fiscale') ? 13 : 0,
        'Nascita' => $campi->ha('data_nascita') ? 8 : 0,
        'Indirizzo' => $campi->ha('indirizzo') ? 18 : 0,
        'Ammissione' => 8,
        'Delibera' => $campi->ha('delibera') ? 10 : 0,
        'Stato' => $campi->ha('stato') ? 8 : 0,
        'Cessazione' => $colonnaCessazione ? 13 : 0,
    ]);
    $somma = array_sum($larghezze);
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>{{ $titolo }}{{ $anno !== null ? ' '.$anno : '' }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 10px; color: #222; }
        .header { border-bottom: 3px solid #0D9488; padding-bottom: 10px; margin-bottom: 16px; }
        .header h1 { font-size: 16px; margin: 0 0 4px 0; }
        .header .assoc-info { font-size: 9px; color: #666; }
        h2.anno { font-size: 13px; margin: 14px 0 6px 0; }
        table.registro { width: 100%; border-collapse: collapse; }
        table.registro th, table.registro td { border: 1px solid #ccc; padding: 4px 5px; font-size: 9px; text-align: left; vertical-align: top; }
        table.registro th { background: #f2f2f2; }
        .muted { color: #777; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; font-size: 8px; color: #999; text-align: center; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $associazione?->nome ?? 'Associazione' }} — {{ $titolo }}{{ $anno !== null ? ' '.$anno : '' }}</h1>
        <div class="assoc-info">
            @if ($associazione?->indirizzo){{ $associazione->indirizzo }}@endif
            @if ($associazione?->citta) — {{ $associazione->cap }} {{ $associazione->citta }} ({{ $associazione->provincia }})@endif
            @if ($associazione?->codice_fiscale) — C.F. {{ $associazione->codice_fiscale }}@elseif ($associazione?->partita_iva) — P.IVA {{ $associazione->partita_iva }}@endif
        </div>
        @if ($campi->avvisoCessati() !== null)
            <div class="assoc-info">{{ $campi->avvisoCessati() }}</div>
        @endif
    </div>

    @isset($archivio)@include('registro._codice-archivio', ['nota' => 'Gli indirizzi non sono riportati.'])@endisset
    {{-- Un blocco di righe (#58): intestazione dell'anno a ogni cambio di
         gruppo; se il blocco riprende un anno iniziato nel blocco precedente
         l'intestazione dice "(segue)". --}}
    @if ($righe === [])
        <p>Nessun socio ammesso{{ $anno !== null ? ' nell\'anno '.$anno : '' }}.</p>
    @endif

    @foreach (collect($righe)->groupBy('anno', true) as $annoGruppo => $righeAnno)
        @php $totaleAnno = $totaliPerAnno[$annoGruppo] ?? count($righeAnno); @endphp
        <h2 class="anno">
            Anno {{ $annoGruppo }} — {{ $totaleAnno }} {{ $totaleAnno === 1 ? 'iscrizione' : 'iscrizioni' }}@if ($loop->first && $annoPrecedente === $annoGruppo) (segue)@endif
        </h2>
        <table class="registro">
            <thead>
                <tr>
                    @foreach ($larghezze as $intestazione => $larghezza)
                        <th style="width: {{ round($larghezza * 100 / $somma, 2) }}%;">{{ $intestazione }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($righeAnno as $riga)
                    @php
                        $socio = $riga['socio'];
                        $cessazione = $riga['cessazione'];
                    @endphp
                    <tr>
                        <td>{{ $riga['progressivo'] }}/{{ $riga['anno'] }}</td>
                        <td>
                            {{ $socio->cognome }} {{ $socio->nome }}
                            @if ($campi->ha('numero_socio'))<div class="muted">Socio n. {{ $socio->numero_socio }}</div>@endif
                        </td>
                        @if ($campi->ha('codice_fiscale'))
                        <td>{{ $socio->codice_fiscale ?: '—' }}</td>
                        @endif
                        @if ($campi->ha('data_nascita'))
                        <td>{{ $socio->data_nascita?->format('d/m/Y') ?? '—' }}</td>
                        @endif
                        @if ($campi->ha('indirizzo'))
                        <td>{{ trim(($socio->indirizzo ?? '').' '.($socio->cap ?? '').' '.($socio->citta ?? '').' '.($socio->provincia ?? '')) ?: '—' }}</td>
                        @endif
                        <td>{{ $socio->data_iscrizione?->format('d/m/Y') }}</td>
                        @if ($campi->ha('delibera'))
                        <td>
                            @if (filled($riga['delibera_numero']))
                                n. {{ $riga['delibera_numero'] }}@if ($riga['delibera_data']) del {{ $riga['delibera_data']->format('d/m/Y') }}@endif
                            @else
                                —
                            @endif
                        </td>
                        @endif
                        @if ($campi->ha('stato'))
                        <td>{{ $socio->stato }}</td>
                        @endif
                        @if ($colonnaCessazione)
                        <td>
                            @if ($cessazione !== null)
                                @if ($campi->ha('cessazione')){{ $cessazione->data?->format('d/m/Y') }} ({{ $cessazione->tipo }})@endif
                                @if ($campi->ha('motivo_cessazione') && filled($cessazione->motivo))<div class="muted">{{ $cessazione->motivo }}</div>@endif
                            @else
                                —
                            @endif
                        </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <div class="footer">
        {{ $titolo }} generato il {{ $generatoIl }} — {{ $associazione?->nome ?? 'Associazione' }}@if ($totaleParti > 1) — parte {{ $parte }} di {{ $totaleParti }}@endif
    </div>
</body>
</html>
