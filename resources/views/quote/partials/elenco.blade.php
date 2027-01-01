{{--
    Elenco delle quote, tabella e card per telefono: lo stesso nella pagina
    delle quote e nella scheda del socio. Richiede $quote, $hasOnlineGateway e
    $asdAttiva; con $daSocio la colonna del socio non c'è e le azioni tornano
    alla scheda.
--}}
@php
    $daSocio ??= false;
    $badgeClass = [
        \App\Models\Quota::STATO_PAGATA => 'success',
        \App\Models\Quota::STATO_DA_PAGARE => 'info',
        \App\Models\Quota::STATO_IN_SCADENZA => 'warning',
        \App\Models\Quota::STATO_SCADUTA => 'danger',
    ];
    $euro = fn (float $v) => '€ '.number_format($v, 2, ',', '.');
    $metodi = [
        'contanti' => ['CASH', 'Contanti'], 'bonifico' => ['BON', 'Bonifico'], 'carta' => ['CARD', 'Carta'],
        'stripe' => ['STR', 'Stripe'], 'paypal' => ['PP', 'PayPal'], 'sepa' => ['SEPA', 'SEPA'], 'satispay' => ['SP', 'Satispay'], 'altro' => ['ALT', 'Altro'],
    ];
@endphp
<div class="table-responsive d-none d-md-block">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>N.</th>
                @unless ($daSocio)<th>Socio</th>@endunless
                <th>Causale</th>
                <th>Metodo</th>
                <th class="text-end">Importo</th>
                <th>Stato</th>
                <th class="text-end"><span class="visually-hidden">Azioni</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($quote as $quota)
                @php
                    $stato = $quota->statoCalcolato();
                    $nomeSocio = $quota->socio ? trim($quota->socio->cognome.' '.$quota->socio->nome) : '—';
                    $metodo = $metodi[strtolower((string) $quota->metodo_pagamento)] ?? null;
                @endphp
                <tr>
                    <td class="mono"><span class="text-primary">Q-{{ strtoupper(substr(str_replace('-', '', $quota->id), -5)) }}</span></td>
                    @unless ($daSocio)
                    <td>
                        <div class="who-cell">
                            <span class="avatar avatar-sm tone-{{ abs(crc32((string) $quota->socio_id)) % 6 }}">{{ $quota->socio ? mb_strtoupper(mb_substr($quota->socio->nome, 0, 1).mb_substr($quota->socio->cognome, 0, 1)) : '?' }}</span>
                            @if ($quota->socio && ! $quota->socio->trashed())
                                <a class="who-name" href="{{ route('soci.show', $quota->socio) }}">{{ $nomeSocio }}</a>
                            @else
                                <span class="who-name">{{ $nomeSocio }}</span>
                            @endif
                        </div>
                    </td>
                    @endunless
                    <td>
                        <div class="text-body">{{ $quota->tipo }} {{ $quota->annoScritto() }}@include('quote.partials.categoria', ['quota' => $quota])</div>
                        <div class="who-sub">{{ $quota->isAnnullata() ? 'annullata il '.\App\Support\OraItaliana::di($quota->annullata_at)?->format('d/m/Y').(filled($quota->motivo_annullamento) ? ': '.$quota->motivo_annullamento : '') : ($quota->data_pagamento ? 'pagata il '.$quota->data_pagamento->format('d/m/Y') : 'scade il '.$quota->data_scadenza?->format('d/m/Y')) }}</div>
                    </td>
                    <td>
                        @if ($metodo)
                            <span class="method-tag">{{ $metodo[0] }}</span> <span class="small">{{ $metodo[1] }}</span>
                        @elseif ($quota->metodo_pagamento)
                            <span class="small">{{ $quota->metodo_pagamento }}</span>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="text-end fw-semibold text-body text-nowrap">{{ $euro((float) $quota->importo) }}@if ($quota->importo_pieno !== null)<div class="small fw-normal text-muted text-wrap">da {{ $euro((float) $quota->importo_pieno) }}: {{ $quota->riduzione_motivo }}</div>@endif</td>
                    <td><span class="badge bg-{{ $badgeClass[$stato] ?? 'secondary' }}">{{ $stato }}</span></td>
                    <td class="text-end text-nowrap">
                        @include('quote.partials.azioni', ['quota' => $quota, 'stato' => $stato, 'hasOnlineGateway' => $hasOnlineGateway, 'asdAttiva' => $asdAttiva, 'daSocio' => $daSocio])
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

{{-- Card mobile --}}
<div class="d-md-none p-3">
    @foreach ($quote as $quota)
        @php $stato = $quota->statoCalcolato(); @endphp
        <div class="card mb-2">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        @unless ($daSocio)
                            <div class="fw-semibold text-body">{{ $quota->socio ? trim($quota->socio->cognome.' '.$quota->socio->nome) : '—' }}</div>
                        @endunless
                        <div class="small text-muted">{{ $quota->tipo }} — {{ $quota->annoScritto() }}@include('quote.partials.categoria', ['quota' => $quota])</div>
                    </div>
                    <span class="badge bg-{{ $badgeClass[$stato] ?? 'secondary' }}">{{ $stato }}</span>
                </div>
                <div class="mt-2 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="fw-semibold text-body">{{ $euro((float) $quota->importo) }}</span>
                        <span class="small text-muted ms-2">@if ($quota->isAnnullata())annullata il {{ \App\Support\OraItaliana::di($quota->annullata_at)?->format('d/m/Y') }}{{ filled($quota->motivo_annullamento) ? ': '.$quota->motivo_annullamento : '' }}@else scad. {{ $quota->data_scadenza?->format('d/m/Y') }}@endif</span>
                    </div>
                    <div>
                        @include('quote.partials.azioni', ['quota' => $quota, 'stato' => $stato, 'hasOnlineGateway' => $hasOnlineGateway, 'asdAttiva' => $asdAttiva, 'daSocio' => $daSocio])
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>
