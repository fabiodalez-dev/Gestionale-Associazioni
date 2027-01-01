{{--
    Ricevuta di pagamento quota NUMERATA per anno (f.21 PIANO-VITA-SOCIALE).
    Variabili: $ricevuta (Ricevuta), $quota (?Quota), $associazione (?Associazione), $socio (?Socio),
    $dati (Ricevuta::datiStampa: istantanea salvata all'emissione, dati correnti per le ricevute storiche),
    $verifica (?DocumentoVerificabile), $verificaUrl (?string), $qr (?string, immagine): codice e QR di verifica pubblica (#77).
--}}
@php
    $dati ??= $ricevuta->datiStampa($quota ?? null, $socio ?? null);
    // Ricevuta di una prenotazione pagata (issue #61) o di una donazione (#379): la causale è nell'istantanea
    $perDonazione = $ricevuta->donazione_id !== null;
    $perPrenotazione = $perDonazione || $ricevuta->isPerPrenotazione();
    // Piede: quello salvato all'emissione (modalità ASD/SSD), la frase di sempre per le altre ricevute
    $piede = nl2br(htmlspecialchars($dati['piede'] ?? \App\Settings\AsdFiscoSettings::PIEDE_PREDEFINITO, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    $euroRicevuta = fn ($valore) => '&euro; '.number_format((float) $valore, 2, ',', '.');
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
        .verifica { margin-top: 28px; border: 1px solid #ddd; padding: 10px; }
        .verifica td { vertical-align: middle; font-size: 11px; }
        .verifica .codice { font-family: DejaVu Sans Mono, monospace; font-size: 14px; font-weight: bold; letter-spacing: 1px; }
        .nota-fiscale { margin-top: 20px; font-size: 11px; border-left: 3px solid #0D9488; padding: 6px 10px; }
        .footer { margin-top: 40px; font-size: 10px; color: #888; border-top: 1px solid #ddd; padding-top: 8px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Ricevuta di {{ $perDonazione ? 'donazione' : 'pagamento' }} n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }}</h1>
        <div class="assoc">{{ $associazione?->nome ?? 'Associazione' }}</div>
        @if (filled($associazione?->indirizzo))
            <div>{{ $associazione->indirizzo }}@if (filled($associazione->citta)), {{ $associazione->cap }} {{ $associazione->citta }} ({{ $associazione->provincia }})@endif</div>
        @endif
        @if (filled($associazione?->codice_fiscale))
            <div>C.F. {{ $associazione->codice_fiscale }}</div>
        @endif
    </div>

    <div class="numero">
        Ricevuta n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }} &mdash; emessa il {{-- Ristampata, ha la stessa data della prima volta e della pagina del QR --}}{{ ($verifica->data_documento ?? \App\Support\OraItaliana::di($ricevuta->emessa_at) ?? \App\Support\OraItaliana::oggi())->format('d/m/Y') }}
    </div>

    @if (! empty($verifica) && $verifica->isAnnullato())
        <p class="nota-fiscale"><strong>Ricevuta annullata{{ $verifica->annullato_at ? ' il '.\App\Support\OraItaliana::di($verifica->annullato_at)?->format('d/m/Y') : '' }}: non vale più come attestazione di pagamento.</strong></p>
    @endif

    <p>
        Si attesta che <strong>{{ filled($dati['intestatario']) ? $dati['intestatario'] : '—' }}</strong>
        @if (filled($dati['numero_socio'])) (socio n. {{ $dati['numero_socio'] }}) @endif
        @if (filled($dati['codice_fiscale'])) &mdash; C.F. {{ $dati['codice_fiscale'] }} @endif
        ha {{ $perDonazione ? 'donato' : 'versato' }} {{ $perPrenotazione ? "l'importo" : 'la quota' }} di seguito {{ $perPrenotazione ? 'dettagliato' : 'dettagliata' }}.
    </p>
    @if (filled($dati['pagante'] ?? null))
        <p>Pagamento effettuato da <strong>{{ $dati['pagante'] }}</strong>@if (filled($dati['pagante_codice_fiscale'] ?? null)) &mdash; C.F. {{ $dati['pagante_codice_fiscale'] }}@endif.</p>
    @endif

    <table class="dettagli">
        <tr><th>{{ $perPrenotazione ? 'Causale' : 'Tipo quota' }}</th><td>{{ $dati['tipo_quota'] ?? ($perPrenotazione ? 'Prenotazione evento' : 'Quota Associativa') }}</td></tr>
        <tr><th>Anno di riferimento</th><td>{{ $ricevuta->anno_riferimento ?? $ricevuta->anno }}</td></tr>
        <tr><th>Importo</th><td class="importo">&euro; {{ number_format((float) $ricevuta->importo, 2, ',', '.') }}</td></tr>
        @if (($dati['imponibile'] ?? null) !== null)
            <tr><th>Imponibile</th><td>{!! $euroRicevuta($dati['imponibile']) !!}</td></tr>
            <tr><th>IVA {{ rtrim(rtrim(number_format((float) $dati['aliquota_iva'], 2, ',', ''), '0'), ',') }}%</th><td>{!! $euroRicevuta($dati['imposta']) !!}</td></tr>
        @endif
        @if (($dati['natura'] ?? null) === \App\Settings\AsdFiscoSettings::NATURA_COMMERCIALE)
            <tr><th>Natura</th><td>Attività commerciale</td></tr>
        @endif
        <tr><th>Data pagamento</th><td>{{ $dati['data_pagamento']?->format('d/m/Y') ?? '—' }}</td></tr>
        <tr><th>Metodo di pagamento</th><td>{{ ucfirst((string) ($dati['metodo_pagamento'] ?? '—')) }}</td></tr>
        @if (filled($dati['riferimento_transazione']))
            <tr><th>Riferimento transazione</th><td>{{ $dati['riferimento_transazione'] }}</td></tr>
        @endif
    </table>

    @if (filled($dati['nota_fiscale'] ?? null))
        <div class="nota-fiscale">{!! nl2br(e($dati['nota_fiscale'])) !!}</div>
    @endif

    @if (! empty($verifica))
        <table class="verifica">
            <tr>
                <td style="width: 130px;"><img src="{{ $qr }}" style="width: 100px; height: 100px;" alt=""></td>
                <td>
                    Codice di verifica: <span class="codice">{{ $verifica->codice_formattato }}</span><br>
                    Per verificare l'autenticità della ricevuta inquadra il QR oppure apri<br>
                    {{ $verificaUrl }}
                </td>
            </tr>
        </table>
    @endif

    <div class="footer">
        Ricevuta n. {{ $ricevuta->numero }}/{{ $ricevuta->anno }} generata il {{ \App\Support\OraItaliana::adesso()->format('d/m/Y H:i') }} — {{ $associazione?->nome }}.
        {!! $piede !!}
    </div>
</body>
</html>
