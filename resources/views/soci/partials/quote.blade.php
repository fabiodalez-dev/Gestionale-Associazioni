{{--
    Quote nella scheda del socio (#178): riepilogo, filtri, CSV e lo stesso
    elenco della pagina delle quote. I dati arrivano da SocioController::show.
--}}
@php
    $euroScheda = fn (float $v) => '€ '.number_format($v, 2, ',', '.');
    $anniQuote = $socio->quote->pluck('anno')->unique()->sortDesc();
    $categorieQuote = $socio->quote->pluck('categoria')->unique();
@endphp
@include('quote.partials.avviso-doppio', ['daSocio' => true])
@include('quote.partials.avviso-link')

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h5 class="m-0">Quote</h5>
    <div class="d-flex flex-wrap gap-2">
        @if ($socio->quote->isNotEmpty())
            <a href="{{ route('quote.export', ['socio' => $socio->id] + $filtroQuote->parametri()) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download"></i>CSV</a>
        @endif
        @can('create', \App\Models\Quota::class)
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#quotaModal" id="btnNuovaQuota"><i class="bi bi-plus-lg"></i>Nuova quota</button>
        @endcan
    </div>
</div>

@if ($socio->quote->isEmpty() && $quoteAnnullate === 0)
    <p class="text-muted">Nessuna quota registrata.</p>
@else
    <div class="row g-3 mb-3" data-riepilogo-quote>
        <div class="col-sm-4"><div class="mini-stat"><div class="l">Versato</div><div class="v">{{ $euroScheda($riepilogoQuote['versato']) }}</div></div></div>
        <div class="col-sm-4"><div class="mini-stat"><div class="l">Da pagare</div><div class="v">{{ $euroScheda($riepilogoQuote['da_pagare']) }}</div></div></div>
        <div class="col-sm-4"><div class="mini-stat"><div class="l">di cui scaduto</div><div class="v {{ $riepilogoQuote['scaduto'] > 0 ? 'text-danger' : '' }}">{{ $euroScheda($riepilogoQuote['scaduto']) }}</div></div></div>
    </div>

    <form method="GET" action="{{ route('soci.show', $socio) }}" class="d-flex flex-wrap gap-2 mb-3" aria-label="Filtra le quote">
        <input type="hidden" name="tab" value="quote-tessere">
        <label class="visually-hidden" for="filtroQuoteAnno">Anno</label>
        <select name="year" id="filtroQuoteAnno" class="form-select form-select-sm w-auto" data-invio-automatico>
            <option value="Tutti">Tutti gli anni</option>
            @foreach ($anniQuote as $annoQuota)
                <option value="{{ $annoQuota }}" @selected($filtroQuote->annoScelto() === $annoQuota)>{{ $annoSociale->etichetta($annoQuota) }}</option>
            @endforeach
        </select>
        <label class="visually-hidden" for="filtroQuoteStato">Stato</label>
        <select name="status" id="filtroQuoteStato" class="form-select form-select-sm w-auto" data-invio-automatico>
            <option value="Tutti">Tutti gli stati</option>
            @foreach (array_filter([\App\Models\Quota::STATO_PAGATA, \App\Models\Quota::STATO_DA_PAGARE, \App\Models\Quota::STATO_IN_SCADENZA, \App\Models\Quota::STATO_SCADUTA, $quoteAnnullate > 0 ? \App\Models\Quota::STATO_ANNULLATA : null]) as $statoQuota)
                <option value="{{ $statoQuota }}" @selected($filtroQuote->stato === $statoQuota)>{{ $statoQuota }}</option>
            @endforeach
        </select>
        {{-- Una sola categoria: niente da scegliere, salvo un filtro già attivo --}}
        @if ($categorieQuote->count() > 1 || $filtroQuote->categoria !== null)
            <label class="visually-hidden" for="filtroQuoteCategoria">Categoria</label>
            <select name="categoria" id="filtroQuoteCategoria" class="form-select form-select-sm w-auto" data-invio-automatico>
                <option value="">Tutte le categorie</option>
                @foreach (\App\Models\Quota::CATEGORIE as $valore => $etichetta)
                    @if ($categorieQuote->contains($valore) || $filtroQuote->categoria === $valore)
                        <option value="{{ $valore }}" @selected($filtroQuote->categoria === $valore)>{{ $etichetta }}</option>
                    @endif
                @endforeach
            </select>
        @endif
        @if ($filtroQuote->attivo())
            <a href="{{ route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere']) }}" class="btn btn-sm btn-ghost">Togli i filtri</a>
        @endif
    </form>

    @if ($quoteFiltrate->isEmpty())
        <p class="text-muted">Nessuna quota con questi filtri.</p>
    @else
        @include('quote.partials.elenco', ['quote' => $quoteFiltrate, 'daSocio' => true])
    @endif
@endif
@include('soci.partials.incassa-insieme')
@include('soci.partials.eventi-pagati')
