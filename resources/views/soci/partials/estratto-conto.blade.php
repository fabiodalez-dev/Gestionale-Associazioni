{{-- Estratto conto del socio (issue #61): addebiti, pagamenti e storni.
     Variabili: $socio. --}}
@php
    $servizioEstratto = app(\App\Services\Economia\EstrattoContoService::class);
    $righeEstratto = $servizioEstratto->righe($socio);
    $saldoEstratto = $servizioEstratto->saldo($socio);
    $puoStornare = auth()->user()?->can('update', new \App\Models\Quota) ?? false;
    $euroEstratto = fn (float $v) => '€ '.number_format($v, 2, ',', '.');
    $progressivo = 0.0;
@endphp

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <div class="text-muted small">Saldo</div>
        <div class="h4 mb-0 {{ $saldoEstratto > 0 ? 'text-danger' : ($saldoEstratto < 0 ? 'text-success' : '') }}" data-saldo="{{ number_format($saldoEstratto, 2, '.', '') }}">
            {{ $euroEstratto(abs($saldoEstratto)) }}
            <span class="small fw-normal text-muted">{{ $saldoEstratto > 0 ? 'da pagare' : ($saldoEstratto < 0 ? 'a credito' : 'in pari') }}</span>
        </div>
    </div>
    <a href="{{ route('soci.estratto-conto.export', $socio) }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download me-1"></i>CSV</a>
</div>

@if ($righeEstratto->isEmpty())
    <p class="text-muted">Nessun movimento: le righe nascono dalle quote del socio e dalle prenotazioni a pagamento del suo account.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
                <tr><th>Data</th><th>Descrizione</th><th>Metodo</th><th class="text-end">Addebito</th><th class="text-end">Pagamento</th><th class="text-end">Saldo</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($righeEstratto as $riga)
                    @php
                        $importoRiga = (float) $riga->importo;
                        $progressivo += $importoRiga;
                        $quotaRiga = $riga->origine_type === (new \App\Models\Quota)->getMorphClass() ? $riga->origine_id : null;
                        $prenotazioneRiga = $riga->origine_type === (new \App\Models\Prenotazione)->getMorphClass() ? $riga->origine_id : null;
                        $parteRiga = $riga->origine_type === (new \App\Models\PagamentoPrenotazione)->getMorphClass() ? \App\Models\PagamentoPrenotazione::query()->find($riga->origine_id) : null;
                    @endphp
                    <tr class="{{ $riga->storno || $riga->isStorno() ? 'text-muted' : '' }}">
                        <td>{{ $riga->data?->format('d/m/Y') }}</td>
                        <td>
                            {{ $riga->descrizione }}
                            @if ($riga->storno)<span class="badge bg-secondary ms-1">stornata</span>@endif
                            @if ($riga->tipo === \App\Models\EstrattoContoRiga::TIPO_PAGAMENTO && $quotaRiga && ! $riga->storno && \Illuminate\Support\Facades\Route::has('quote.ricevuta'))
                                <a href="{{ route('quote.ricevuta', $quotaRiga) }}" class="small ms-1"><i class="bi bi-receipt"></i>Ricevuta</a>
                            @endif
                            @if ($riga->tipo === \App\Models\EstrattoContoRiga::TIPO_PAGAMENTO && $prenotazioneRiga && ! $riga->storno && \Illuminate\Support\Facades\Route::has('prenotazioni.ricevuta'))
                                <a href="{{ route('prenotazioni.ricevuta', $prenotazioneRiga) }}" class="small ms-1"><i class="bi bi-receipt"></i>Ricevuta</a>
                            @endif
                            @if ($parteRiga !== null && ! $riga->isStorno() && ! $riga->storno)
                                <a href="{{ route('prenotazioni.ricevuta', [$parteRiga->prenotazione_id, 'pagamento' => $parteRiga->id]) }}" class="small ms-1"><i class="bi bi-receipt"></i>Ricevuta</a>
                            @endif
                        </td>
                        <td>{{ $riga->metodo }}</td>
                        <td class="text-end">{{ $importoRiga > 0 ? $euroEstratto($importoRiga) : '' }}</td>
                        <td class="text-end">{{ $importoRiga < 0 ? $euroEstratto(-$importoRiga) : '' }}</td>
                        <td class="text-end">{{ $euroEstratto($progressivo) }}</td>
                        <td class="text-end">
                            @if ($puoStornare && ! $riga->isStorno() && ! $riga->storno)
                                <form method="POST" action="{{ route('soci.estratto-conto.storna', [$socio, $riga->id]) }}" class="d-flex gap-1 justify-content-end">
                                    @csrf
                                    <label class="visually-hidden" for="motivo-{{ $riga->id }}">Motivo dello storno</label>
                                    <input type="text" name="motivo" id="motivo-{{ $riga->id }}" class="form-control form-control-sm" style="max-width: 12rem" maxlength="255" required placeholder="Motivo">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" data-conferma="Stornare questa riga? Lo storno non si può annullare.">Storna</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
