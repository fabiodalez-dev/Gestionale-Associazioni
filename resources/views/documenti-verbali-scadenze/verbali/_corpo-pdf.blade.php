{{-- Testo e firme di un verbale nei PDF: $verbale, $verifica, $cambiato, $allegati (FirmaVerbale::perPdf), $qr facoltativo --}}
@php
    // Il testo tiene gli spazi com'è scritto, ma una tabulazione rende non valido il PDF/A
    $senzaTab = fn (string $testo): string => str_replace("\t", '    ', $testo);
@endphp
    <h2 class="titolo">{{ $verbale->titolo }}</h2>
    <div class="meta">
        @if ($verbale->numero_completo)
            <span class="badge">Verbale n. {{ $verbale->numero_completo }}</span>
            &nbsp;
        @endif
        <span class="badge">{{ $verbale->tipo_riunione }}</span>
        &nbsp; Data riunione: <strong>{{ $verbale->data_riunione->format('d/m/Y') }}</strong>
        @if ($verbale->evento)
            &nbsp; Evento collegato: <strong>{{ $verbale->evento->titolo }}</strong>@if ($verbale->evento->data_evento) ({{ $verbale->evento->data_evento->format('d/m/Y') }})@endif
        @endif
    </div>

    @if ($verbale->presenti)
        <div class="sezione">
            <h3>Presenti</h3>
            <div class="testo">{{ $senzaTab($verbale->presenti) }}</div>
        </div>
    @endif

    @if ($verbale->ordine_del_giorno)
        <div class="sezione">
            <h3>Ordine del Giorno</h3>
            <div class="testo">{{ $senzaTab($verbale->ordine_del_giorno) }}</div>
        </div>
    @endif

    @if ($verbale->deliberazioni)
        <div class="sezione">
            <h3>Deliberazioni</h3>
            <div class="testo">{{ $senzaTab($verbale->deliberazioni) }}</div>
        </div>
    @endif

    @if ($allegati !== [])
        <div class="sezione">
            <h3>Allegati</h3>
            <div>{{ implode('; ', $allegati) }}</div>
        </div>
    @endif

    @if ($verbale->approvato)
        <div class="approvazione">
            <strong>Verbale approvato</strong>
            da {{ $verbale->approvatoDa?->nome_completo ?? 'N/D' }}
            @if ($verbale->data_approvazione) in data {{ $verbale->data_approvazione->format('d/m/Y') }} @endif
        </div>
    @endif

    @if ($verbale->firmatari->isNotEmpty())
        <div class="sezione" style="margin-top: 18px;">
            <h3>Firmatari</h3>
            <table class="firme">
                <thead>
                    <tr>
                        <th>Nominativo</th>
                        <th>Ruolo</th>
                        <th>Firma</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($verbale->firmatari as $firmatario)
                        <tr>
                            <td>{{ $firmatario->nominativo }}</td>
                            <td>{{ $firmatario->ruolo ?: '—' }}</td>
                            <td>
                                {{ $firmatario->descrizioneFirma() }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($verifica)
                <table style="margin-top: 8px;"><tr>
                    @if (isset($qr))<td style="width: 80px;"><img src="{{ $qr($verifica) }}" alt="" style="width: 70px; height: 70px;"></td>@endif
                    <td style="font-size: 9px;">
                        Codice di verifica: <strong>{{ $verifica->codice_formattato }}</strong>, da controllare su {{ route('verifica-documento.show') }}<br>
                        Impronta SHA-256 di testo e allegati firmati: {{ $verifica->impronta }}
                    </td>
                </tr></table>
            @endif
            @if ($cambiato)
                <p><strong>Attenzione: testo o allegati non corrispondono più all'impronta firmata.</strong></p>
            @endif
        </div>
    @else
        <div class="riga-firma">
            <span class="linea">Il Presidente</span>
            <span class="linea">Il Segretario</span>
        </div>
    @endif
