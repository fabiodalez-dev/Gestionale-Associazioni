{{--
    Quota di un'iscrizione a un corso (modalità ASD/SSD): la quota unica,
    oppure il totale delle rate con quante sono pagate (fase 7). Richiede
    $iscrizione con le relazioni quota e quote caricate.
--}}
@php($quoteIscrizione = $iscrizione->quote)
@if ($quoteIscrizione->count() > 1)
    @php($pagate = $quoteIscrizione->filter(fn ($q) => $q->isPagata())->count())
    € {{ number_format((float) $quoteIscrizione->sum('importo'), 2, ',', '.') }}
    <span class="badge {{ $pagate === $quoteIscrizione->count() ? 'bg-success' : 'bg-warning' }} ms-1" data-rate-iscrizione>{{ $pagate }}/{{ $quoteIscrizione->count() }} rate pagate</span>
@elseif ($iscrizione->quota)
    € {{ number_format((float) $iscrizione->quota->importo, 2, ',', '.') }}
    <span class="badge {{ $iscrizione->quota->isPagata() ? 'bg-success' : 'bg-warning' }} ms-1">{{ $iscrizione->quota->isPagata() ? 'Pagata' : 'Da pagare' }}</span>
@else
    —
@endif
