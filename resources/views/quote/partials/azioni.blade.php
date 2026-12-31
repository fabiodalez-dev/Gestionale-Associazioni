{{-- Azioni per riga quota (tabella desktop e card mobile) --}}
@php
    $socioNome = $quota->socio ? trim($quota->socio->cognome.' '.$quota->socio->nome) : '—';
    $payData = [
        'pay_url' => route('quote.pagamento', $quota),
        'socio_nome' => $socioNome,
        'importo' => number_format((float) $quota->importo, 2, ',', '.'),
    ];
    // Modalità ASD/SSD: chi paga per un socio minorenne è di solito il tutore
    if (($asdAttiva ?? false) && $quota->socio?->isMinorenne() && $quota->socio->hasTutore()) {
        $payData['pagante_nome'] = $quota->socio->tutore_nome;
        $payData['pagante_codice_fiscale'] = $quota->socio->tutore_codice_fiscale;
    }
    $payData = json_encode($payData);
    $editData = json_encode([
        'update_url' => route('quote.update', $quota),
        'socio_id' => $quota->socio_id,
        'socio_nome' => $socioNome,
        'anno' => $quota->anno,
        'importo' => (string) $quota->importo,
        'data_scadenza' => $quota->data_scadenza?->toDateString(),
        'tipo' => $quota->tipo,
        'categoria' => $quota->categoria,
        'categoria_nome' => $quota->etichettaCategoria(),
        'categoria_fissa' => ! $quota->categoriaModificabile(),
    ]);
@endphp
@if ($quota->isAnnullata())
    @can('annulla', $quota)
        <form method="POST" action="{{ route('quote.ripristina', $quota->id) }}" class="d-inline" data-conferma="Ripristinare questa quota? Torna da pagare.">
            @csrf
            @if ($daSocio ?? false)<input type="hidden" name="da" value="socio">@endif
            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i> Ripristina</button>
        </form>
    @endcan
@else
<div class="btn-group btn-group-sm" role="group">
    @if ($stato !== \App\Models\Quota::STATO_PAGATA)
        @can('registraPagamento', $quota)
            <button type="button"
                    class="btn btn-outline-success"
                    data-bs-toggle="modal"
                    data-bs-target="#pagamentoModal"
                    data-quota-pay="{{ $payData }}"
                    title="Registra pagamento">
                <i class="bi bi-cash-coin"></i>
            </button>
            @if ($hasOnlineGateway)
                <form method="POST" action="{{ route('quote.payment-link', $quota) }}" class="d-inline">
                    @csrf
                    @if ($daSocio ?? false)<input type="hidden" name="da" value="socio">@endif
                    <button type="submit" class="btn btn-outline-primary" title="Genera link pagamento">
                        <i class="bi bi-link-45deg"></i>
                    </button>
                </form>
            @endif
        @endcan
    @else
        <a href="{{ route('quote.ricevuta', ['quota' => $quota] + (($daSocio ?? false) ? ['da' => 'socio'] : [])) }}" class="btn btn-outline-secondary" title="Scarica ricevuta PDF">
            <i class="bi bi-file-earmark-pdf"></i>
        </a>
    @endif
    @can('update', $quota)
        <button type="button"
                class="btn btn-outline-secondary"
                data-bs-toggle="modal"
                data-bs-target="#quotaModal"
                data-quota-edit="{{ $editData }}"
                title="Modifica">
            <i class="bi bi-pencil"></i>
        </button>
    @endcan
    @if ($stato !== \App\Models\Quota::STATO_PAGATA)
        @can('annulla', $quota)
            <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#annullaQuotaModal"
                    data-quota-annulla="{{ json_encode(['url' => route('quote.annulla', $quota), 'quota' => $socioNome.', '.$quota->tipo.' '.$quota->annoScritto()]) }}"
                    title="Annulla: non è più dovuta">
                <i class="bi bi-slash-circle"></i>
            </button>
        @endcan
    @endif
    @can('delete', $quota)
        <form method="POST" action="{{ route('quote.destroy', $quota) }}" class="d-inline"
              data-conferma="Eliminare definitivamente questa quota?">
            @csrf
            @method('DELETE')
            @if ($daSocio ?? false)<input type="hidden" name="da" value="socio">@endif
            <button type="submit" class="btn btn-outline-danger" title="Elimina">
                <i class="bi bi-trash"></i>
            </button>
        </form>
    @endcan
</div>
@endif
