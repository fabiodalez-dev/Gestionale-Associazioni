@extends('layouts.app')

@section('title', 'Pagamenti da verificare')

@section('content')
@php
    $euro = fn ($v) => $v === null ? '—' : '€ '.number_format((float) $v, 2, ',', '.');
    $etichetteStato = [\App\Models\PagamentoDaVerificare::STATO_DA_VERIFICARE => 'Da verificare'] + \App\Models\PagamentoDaVerificare::ESITI;
@endphp

<div class="page-head">
    <div>
        <div class="crumb">Economia / <a href="{{ route('quote.index') }}">Quote e pagamenti</a> / <span>Da verificare</span></div>
        <h1>Pagamenti da verificare</h1>
    </div>
    <div class="actions">
        @if ($tutti)
            <a href="{{ route('quote.da-verificare') }}" class="btn btn-outline-secondary">Solo da verificare</a>
        @else
            <a href="{{ route('quote.da-verificare', ['tutti' => 1]) }}" class="btn btn-outline-secondary">Mostra anche i risolti</a>
        @endif
    </div>
</div>

<p class="text-muted">Secondi incassi su quote, acconti o saldi già pagati, incassi online arrivati per una quota nel frattempo annullata o eliminata, o per una prenotazione scaduta che non aveva più posto: la quota o la prenotazione resta com'è e non viene emessa un'altra ricevuta. Il rimborso si fa a mano dal gateway o in sede; qui si registra com'è stato chiuso.</p>

<div class="card">
    <div class="table-responsive">
        <table class="table mb-0 align-middle">
            <thead>
                <tr><th>Ricevuto il</th><th>Socio</th><th>Quota</th><th>Metodo</th><th>Transazione</th><th class="text-end">Importo</th><th>Stato</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($pagamenti as $p)
                    <tr>
                        <td>{{ \App\Support\OraItaliana::di($p->ricevuto_il)?->format($p->ricevuto_il?->isStartOfDay() ? 'd/m/Y' : 'd/m/Y H:i') }}</td>
                        <td>{{ $p->socio?->nome_completo ?? '—' }}</td>
                        <td>
                            @if ($p->quota)
                                Anno {{ $p->quota->annoScritto() }} · {{ $euro($p->quota->importo) }}
                                <div class="small text-muted">{{ $p->quota->isAnnullata() ? 'annullata il '.\App\Support\OraItaliana::di($p->quota->annullata_at)?->format('d/m/Y').', si può ripristinare' : ($p->quota->isPagata() ? 'pagata il '.$p->quota->data_pagamento->format('d/m/Y').' ('.($p->quota->metodo_pagamento ?? '—').')' : 'ancora da pagare') }}</div>
                            @else
                                <span class="text-muted">{{ $p->diPrenotazione() ? 'Prenotazione di un evento' : ($p->diPagamentoUnico() ? 'Pagamento unico' : 'Quota eliminata') }}</span>
                            @endif
                        </td>
                        <td>{{ $p->gateway }}</td>
                        <td class="small mono">{{ $p->transaction_id ?? '—' }}</td>
                        <td class="text-end">{{ $euro($p->importo) }}</td>
                        <td>
                            <span class="badge bg-{{ $p->isDaVerificare() ? 'warning text-dark' : 'secondary' }}">{{ $etichetteStato[$p->stato] ?? $p->stato }}</span>
                            @if ($p->nota)<div class="small text-muted">{{ $p->nota }}</div>@endif
                            @if ($p->risolto_il)<div class="small text-muted">{{ \App\Support\OraItaliana::di($p->risolto_il)?->format('d/m/Y') }}{{ $p->risoltoDa ? ' · '.$p->risoltoDa->nome : '' }}</div>@endif
                        </td>
                        <td>
                            @if ($p->isDaVerificare())
                                <form method="POST" action="{{ route('quote.da-verificare.risolvi', $p->id) }}" class="d-flex gap-1 flex-wrap">
                                    @csrf
                                    <label class="visually-hidden" for="esito-{{ $p->id }}">Esito</label>
                                    <select name="esito" id="esito-{{ $p->id }}" class="form-select form-select-sm" required>
                                        @foreach (\App\Models\PagamentoDaVerificare::ESITI as $valore => $etichetta)
                                            <option value="{{ $valore }}">{{ $etichetta }}</option>
                                        @endforeach
                                    </select>
                                    <label class="visually-hidden" for="nota-{{ $p->id }}">Nota</label>
                                    <input type="text" name="nota" id="nota-{{ $p->id }}" class="form-control form-control-sm" maxlength="1000" placeholder="Nota (facoltativa)">
                                    <button type="submit" class="btn btn-sm btn-primary">Salva</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">Nessun pagamento da verificare.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="mt-3">{{ $pagamenti->links() }}</div>
@endsection
