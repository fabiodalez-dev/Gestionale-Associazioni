{{-- Azioni contestuali per stato (spec soci §2.6) --}}
@if ($socio->domanda_da_decidere)
    <a href="{{ route('richieste-iscrizione.index') }}" class="btn btn-sm btn-outline-primary">Domanda da decidere</a>
@elseif ($socio->stato === \App\Models\Socio::STATO_IN_ATTESA)
    @can('update', $socio)
    <form method="POST" action="{{ route('soci.approva', $socio) }}" class="d-inline">
        @csrf
        <button type="submit" class="btn btn-sm btn-success" title="Approva pre-iscrizione">
            <i class="bi bi-check-lg"></i> Approva
        </button>
    </form>
    @endcan
    @can('delete', $socio)
    <form method="POST" action="{{ route('soci.rifiuta', $socio) }}" class="d-inline"
          data-conferma="Rifiutare ed eliminare definitivamente questa pre-iscrizione?">
        @csrf
        <button type="submit" class="btn btn-sm btn-outline-danger" title="Rifiuta">
            <i class="bi bi-x-lg"></i> Rifiuta
        </button>
    </form>
    @endcan
@elseif ($socio->stato === \App\Models\Socio::STATO_IN_ATTESA_DI_PAGAMENTO)
    {{-- Basta il permesso dell'incasso: anche per chi, come il Tesoriere, i soci li vede soltanto --}}
    @if (auth()->user()?->can('iscrizioni.incasso') && auth()->user()->can('view', $socio))
    @php $dovuta = $calcoloQuota->ingresso($socio); @endphp
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal"
            data-bs-target="#confermaPagamentoModal"
            data-socio-id="{{ $socio->id }}"
            data-socio-nome="{{ $socio->nome_completo }}"
            data-importo="{{ number_format($dovuta['importo'], 2, '.', '') }}"
            data-riduzione="{{ $dovuta['riduzione_motivo'] === null ? '' : $dovuta['riduzione_motivo'].', invece di '.number_format((float) $dovuta['importo_pieno'], 2, ',', '.').' €' }}"
            data-action="{{ route('soci.conferma-pagamento', $socio) }}">
        <i class="bi bi-cash-coin"></i> Conferma pagamento
    </button>
    @endif
    @can('delete', $socio)
    <form method="POST" action="{{ route('soci.rifiuta', $socio) }}" class="d-inline"
          data-conferma="Rifiutare ed eliminare definitivamente questa pre-iscrizione?">
        @csrf
        <button type="submit" class="btn btn-sm btn-icon btn-ghost btn-ghost-danger" title="Rifiuta" aria-label="Rifiuta">
            <i class="bi bi-x-lg"></i>
        </button>
    </form>
    @endcan
@else
    @can('update', $socio)
    <a href="{{ route('soci.edit', $socio) }}" class="btn btn-sm btn-icon btn-ghost" title="Modifica" aria-label="Modifica">
        <i class="bi bi-pencil"></i>
    </a>
    @endcan
    @can('delete', $socio)
    <form method="POST" action="{{ route('soci.destroy', $socio) }}" class="d-inline"
          data-conferma="Spostare il socio nel cestino?">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-sm btn-icon btn-ghost btn-ghost-danger" title="Elimina" aria-label="Elimina">
            <i class="bi bi-trash"></i>
        </button>
    </form>
    @endcan
@endif
