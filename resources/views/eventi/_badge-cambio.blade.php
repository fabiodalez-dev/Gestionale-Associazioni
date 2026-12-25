{{-- Evento annullato o rinviato: stesso badge nel pannello e sul sito --}}
@if ($evento?->isAnnullato())
    <span class="badge text-bg-danger text-nowrap">{{ __('Annullato') }}</span>
@elseif ($evento?->isRinviato())
    <span class="badge text-bg-warning text-nowrap">{{ __('Nuova data') }}</span>
@endif
