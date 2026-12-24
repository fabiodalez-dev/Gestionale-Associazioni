{{-- Badge di stato di una prenotazione --}}
@php /** @var \App\Models\Prenotazione $prenotazione */ @endphp
@switch($prenotazione->stato)
    @case(\App\Models\Prenotazione::STATO_CONFERMATA)
        <span class="badge text-bg-success">{{ __('Confermata') }}</span>
        @break
    @case(\App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
        <span class="badge text-bg-warning">{{ __('In attesa di pagamento') }}</span>
        @break
    @case(\App\Models\Prenotazione::STATO_ACCONTO_PAGATO)
        <span class="badge text-bg-warning">{{ __('Acconto pagato') }}</span>
        @break
    @case(\App\Models\Prenotazione::STATO_IN_APPROVAZIONE)
        <span class="badge text-bg-primary">{{ __('In attesa di approvazione') }}</span>
        @break
    @case(\App\Models\Prenotazione::STATO_LISTA_ATTESA)
        <span class="badge text-bg-info">{{ __('Lista d\'attesa') }}</span>
        @break
    @case(\App\Models\Prenotazione::STATO_SCADUTA)
        <span class="badge text-bg-secondary">{{ __('Scaduta') }}</span>
        @break
    @default
        <span class="badge text-bg-secondary">{{ __('Annullata') }}</span>
@endswitch
