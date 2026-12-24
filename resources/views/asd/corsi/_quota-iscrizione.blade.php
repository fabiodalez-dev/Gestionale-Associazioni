{{--
    Quota di un'iscrizione a un corso (modalità ASD/SSD): la quota unica,
    oppure il totale delle quote (rate, o carnet più servizi) con quante sono
    pagate (fase 7). Unisce la quota collegata e quelle che puntano
    all'iscrizione, senza doppioni. Richiede $iscrizione con le relazioni
    quota e quote caricate. Importi e pagamenti solo con quote.view, nella
    scheda del socio come nella pagina del corso.
--}}
@can('viewAny', \App\Models\Quota::class)
@php
    $quoteIscrizione = $iscrizione->quote
        ->concat($iscrizione->quota ? [$iscrizione->quota] : [])
        ->unique('id')
        ->values();
    $pagate = $quoteIscrizione->filter(fn ($q) => $q->isPagata())->count();
    // Carnet più servizi: la quota del carnet non è una rata dell'iscrizione
    $soloRate = $iscrizione->quota === null || $iscrizione->quote->contains('id', $iscrizione->quota->id);
    $unica = $quoteIscrizione->first();
@endphp
@if ($quoteIscrizione->count() > 1)
    € {{ number_format((float) $quoteIscrizione->sum('importo'), 2, ',', '.') }}
    <span class="badge {{ $pagate === $quoteIscrizione->count() ? 'bg-success' : 'bg-warning' }} ms-1" data-rate-iscrizione>{{ $pagate }}/{{ $quoteIscrizione->count() }} {{ $soloRate ? 'rate pagate' : 'quote pagate' }}</span>
@elseif ($unica)
    € {{ number_format((float) $unica->importo, 2, ',', '.') }}
    <span class="badge {{ $unica->isPagata() ? 'bg-success' : 'bg-warning' }} ms-1">{{ $unica->isPagata() ? 'Pagata' : 'Da pagare' }}</span>
@else
    —
@endif
@else
    —
@endcan
