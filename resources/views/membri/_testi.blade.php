{{-- Testi dell'associazione e consensi da rivedere, in cima ai documenti dei soci. --}}
@if ($consensi !== [])
    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">{{ __('Consensi con un testo nuovo') }}</h2>
        <p>{{ __('Il testo è cambiato: dicci di nuovo se sei d\'accordo. Puoi anche rispondere di no.') }}</p>
        @foreach ($consensi as $consenso)
            <div class="border-top pt-3 mt-3">
                <p class="text-break">{{ $consenso['testo'] }} @if ($consenso['link_url']) <a href="{{ $consenso['link_url'] }}" target="_blank" rel="noopener">{{ __('Maggiori informazioni') }}</a> @endif</p>
                @if ($puoConfermare)
                    <form method="POST" action="{{ $pagina->rotta('consensi.rispondi') }}" class="d-flex flex-wrap gap-2">
                        @csrf
                        <input type="hidden" name="chiave" value="{{ $consenso['chiave'] }}">
                        <button type="submit" name="risposta" value="1" class="btn btn-outline-primary">{{ __('Sono d\'accordo') }}</button>
                        <button type="submit" name="risposta" value="0" class="btn btn-outline-primary">{{ __('Non sono d\'accordo') }}</button>
                    </form>
                @else
                    <p class="text-muted mb-0">{{ __('Per un minorenne risponde chi ne ha la tutela.') }}</p>
                @endif
            </div>
        @endforeach
    </div></div>
@endif

@if ($testi->isNotEmpty())
    <h2 class="h5 mt-4">{{ __('Testi dell\'associazione') }}</h2>
    <div class="list-group">
        @foreach ($testi as ['versione' => $versione, 'letta' => $letta])
            <a href="{{ $pagina->rotta('testi.show', $versione->id) }}" class="list-group-item list-group-item-action py-3">
                <span class="d-flex flex-wrap justify-content-between gap-2">
                    <span class="fw-semibold text-break">{{ $versione->titolo }}</span>
                    @if ($letta)
                        <span class="badge text-bg-secondary">{{ __('Letto il :data', ['data' => $letta->timezone('Europe/Rome')->format('d/m/Y')]) }}</span>
                    @elseif ($versione->chiedi_presa_visione)
                        <span class="badge text-bg-warning">{{ __('Da leggere') }}</span>
                    @endif
                </span>
                <span class="d-block text-muted">{{ __('Versione :numero, in vigore dal :data', ['numero' => $versione->numero, 'data' => $versione->valida_dal?->format('d/m/Y')]) }}</span>
            </a>
        @endforeach
    </div>
@endif
