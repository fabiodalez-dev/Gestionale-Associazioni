{{--
    Ricevuta di pagamento quota NUMERATA per anno (f.21 PIANO-VITA-SOCIALE).
    Variabili: $ricevuta (Ricevuta), $quota (?Quota), $associazione (?Associazione), $socio (?Socio),
    $dati (Ricevuta::datiStampa: istantanea salvata all'emissione, dati correnti per le ricevute storiche),
    $verifica (?DocumentoVerificabile), $verificaUrl (?string), $qrSvg (?string): codice e QR di verifica pubblica (#77).
--}}
@php
    $dati ??= $ricevuta->datiStampa($quota ?? null, $socio ?? null);
    // Ricevuta di una prenotazione pagata (issue #61): la causale è nell'istantanea
    $perPrenotazione = $ricevuta->prenotazione_id !== null;
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Ricevuta n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #333; }
        .header { border-bottom: 3px solid #0D9488; padding-bottom: 12px; margin-bottom: 24px; }
        .header h1 { color: #0D9488; font-size: 20px; margin: 0 0 4px 0; }
        .header .assoc { font-size: 14px; font-weight: bold; }
        .numero { font-size: 14px; font-weight: bold; margin: 12px 0; }
        table.dettagli { width: 100%; border-collapse: collapse; margin-top: 16px; }
        table.dettagli th, table.dettagli td { border: 1px solid #ddd; padding: 8px 10px; text-align: left; }
        table.dettagli th { background: #f8f9fa; width: 40%; }
        .importo { font-size: 18px; font-weight: bold; color: #0D9488; }
        .detrazione { margin-top: 20px; padding: 10px; border: 1px solid #ddd; background: #f8f9fa; font-size: 11px; line-height: 1.5; }
        .verifica { margin-top: 28px; border: 1px solid #ddd; padding: 10px; }
        .verifica td { vertical-align: middle; font-size: 11px; }
        .verifica .codice { font-family: DejaVu Sans Mono, monospace; font-size: 14px; font-weight: bold; letter-spacing: 1px; }
        .footer { margin-top: 40px; font-size: 10px; color: #888; border-top: 1px solid #ddd; padding-top: 8px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Ricevuta di pagamento n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }}</h1>
        <div class="assoc">{{ $associazione?->nome ?? 'Associazione' }}</div>
        @if (filled($associazione?->indirizzo))
            <div>{{ $associazione->indirizzo }}@if (filled($associazione->citta)), {{ $associazione->cap }} {{ $associazione->citta }} ({{ $associazione->provincia }})@endif</div>
        @endif
        @if (filled($associazione?->codice_fiscale))
            <div>C.F. {{ $associazione->codice_fiscale }}</div>
        @endif
    </div>

    <div class="numero">
        Ricevuta n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }} &mdash; emessa il {{ $ricevuta->emessa_at?->format('d/m/Y') ?? now()->format('d/m/Y') }}
    </div>

    <p>
        Si attesta che <strong>{{ filled($dati['intestatario']) ? $dati['intestatario'] : '—' }}</strong>
        @if (filled($dati['numero_socio'])) (socio n. {{ $dati['numero_socio'] }}) @endif
        @if (filled($dati['codice_fiscale'])) &mdash; C.F. {{ $dati['codice_fiscale'] }} @endif
        ha versato {{ $perPrenotazione ? "l'importo" : 'la quota' }} di seguito {{ $perPrenotazione ? 'dettagliato' : 'dettagliata' }}.
    </p>

    <table class="dettagli">
        <tr><th>{{ $perPrenotazione ? 'Causale' : 'Tipo quota' }}</th><td>{{ $dati['tipo_quota'] ?? ($perPrenotazione ? 'Prenotazione evento' : 'Quota Associativa') }}</td></tr>
        <tr><th>Anno di riferimento</th><td>{{ $ricevuta->anno }}</td></tr>
        <tr><th>Importo</th><td class="importo">&euro; {{ number_format((float) $ricevuta->importo, 2, ',', '.') }}</td></tr>
        <tr><th>Data pagamento</th><td>{{ $dati['data_pagamento']?->format('d/m/Y') ?? '—' }}</td></tr>
        <tr><th>Metodo di pagamento</th><td>{{ ucfirst((string) ($dati['metodo_pagamento'] ?? '—')) }}</td></tr>
        @if (filled($dati['riferimento_transazione']))
            <tr><th>Riferimento transazione</th><td>{{ $dati['riferimento_transazione'] }}</td></tr>
        @endif
    </table>

    {{-- Detrazione delle spese sportive dei ragazzi da 5 a 18 anni (#113): testo
         salvato nell'istantanea, stampato solo con i dati completi --}}
    @if (filled($ricevuta->detrazione_testo))
        <div class="detrazione">{{ $ricevuta->detrazione_testo }}</div>
    @endif

    @if (! empty($verifica))
        <table class="verifica">
            <tr>
                <td style="width: 130px;">{!! $qrSvg !!}</td>
                <td>
                    Codice di verifica: <span class="codice">{{ $verifica->codice_formattato }}</span><br>
                    Per verificare l'autenticità della ricevuta inquadra il QR oppure apri<br>
                    {{ $verificaUrl }}
                </td>
            </tr>
        </table>
    @endif

    <div class="footer">
        Ricevuta n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }} generata il {{ now()->format('d/m/Y H:i') }} — {{ $associazione?->nome }}.
        Documento non valido ai fini fiscali se non accompagnato dalle registrazioni contabili dell'associazione.
    </div>
</body>
</html>
