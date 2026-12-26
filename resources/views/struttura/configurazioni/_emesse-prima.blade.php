{{--
    Tessere e quote registrate prima dell'inizio dell'anno sociale (issue
    #220): la scelta fra anno nuovo e anno prima, finché ci sono casi.
    Richiede $associazione, $annoSociale e $anni da ProlungaTessereStagione::riepilogo().
--}}
@foreach (collect($anni)->where('emesse_prima', '>', 0) as $riga)
    @php
        $esame = app(\App\Services\Tessere\TessereEmessePrima::class)->esame($associazione, $annoSociale, $riga['anno']);
        $nuovo = $annoSociale->etichetta($riga['anno']);
        $prima = $annoSociale->etichetta($riga['anno'] - 1);
        $quante = ($riga['emesse_prima'] === 1 ? 'una tessera' : $riga['emesse_prima'].' tessere').' e '.($esame['quote'] === 1 ? 'una quota' : $esame['quote'].' quote');
        $precedenti = $esame['soci_anni_precedenti'] === 0 ? '' : 'Per '.($esame['soci_anni_precedenti'] === 1 ? 'un socio' : $esame['soci_anni_precedenti'].' soci')
            .' passano all\'anno prima anche gli anni precedenti, fino al '.$annoSociale->etichetta($esame['primo_anno']).'.';
    @endphp
    <div class="alert alert-warning mt-3 mb-0" role="group" aria-labelledby="emesse_prima_{{ $riga['anno'] }}" data-emesse-prima="{{ $riga['anno'] }}">
        <h4 class="h6" id="emesse_prima_{{ $riga['anno'] }}"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Da decidere: {{ $quante }} di prima del {{ $riga['inizio'] }}</h4>
        <p class="mb-2">Ora contano per il {{ $nuovo }}, ma le tessere scadono prima. Finché non scegli, questi soci non si possono rinnovare, e dopo la scadenza restano senza una tessera valida.</p>
        <div class="d-flex flex-wrap gap-2">
            @if ($esame['spostabili'] > 0)
                <form method="POST" action="{{ route('configurazioni.anno-sociale.emesse-prima') }}"
                      data-conferma="Passare al {{ $prima }} tessere e quote di {{ $esame['spostabili'] === 1 ? 'un socio' : $esame['spostabili'].' soci' }}?{{ $precedenti === '' ? '' : ' '.$precedenti }} Lo spostamento non si può annullare, nemmeno tornando all'anno solare.">
                    @csrf
                    <input type="hidden" name="anno" value="{{ $riga['anno'] }}">
                    <input type="hidden" name="scelta" value="{{ \App\Http\Requests\Struttura\TessereEmessePrimaRequest::ANNO_PRIMA }}">
                    <button type="submit" class="btn btn-sm btn-warning">Valevano per il {{ $prima }}</button>
                </form>
            @endif
            <form method="POST" action="{{ route('configurazioni.anno-sociale.emesse-prima') }}"
                  data-conferma="Portare {{ $riga['emesse_prima'] === 1 ? 'una tessera' : $riga['emesse_prima'].' tessere' }} alla fine del {{ $nuovo }}? Questi soci non pagheranno un'altra quota per il {{ $nuovo }}.">
                @csrf
                <input type="hidden" name="anno" value="{{ $riga['anno'] }}">
                <input type="hidden" name="scelta" value="{{ \App\Http\Requests\Struttura\TessereEmessePrimaRequest::VALGONO_ANCORA }}">
                <button type="submit" class="btn btn-sm btn-outline-dark">Valgono anche per il {{ $nuovo }}</button>
            </form>
        </div>
        <ul class="small mt-2 mb-0">
            <li>Con il {{ $prima }} questi soci possono rinnovare per il {{ $nuovo }}. Numeri e scadenze delle tessere, importi, pagamenti, ricevute e prima nota non cambiano.</li>
            @if ($precedenti !== '')
                <li>{{ $precedenti }} Ogni tessera e ogni quota scala di un anno, così nessuno ne ha due nello stesso anno. Le statistiche e i totali per anno di quota, anche quelli passati, seguono lo spostamento.</li>
            @endif
            <li>Con il {{ $nuovo }} le tessere durano fino alla fine dell'anno sociale, senza un'altra quota.</li>
        </ul>
        @if ($esame['bloccati'] !== [])
            <details class="mt-2">
                <summary>{{ count($esame['bloccati']) === 1 ? 'Un socio non si può' : count($esame['bloccati']).' soci non si possono' }} passare al {{ $prima }}</summary>
                <ul class="small mb-0">
                    @foreach ($esame['bloccati'] as $bloccato)
                        <li><a href="{{ route('soci.show', $bloccato['socio_id']) }}">{{ $bloccato['nome'] }}</a>: {{ $bloccato['motivo'] }}</li>
                    @endforeach
                </ul>
                <p class="small mb-0">Risolvi il motivo e riprova, oppure falle valere anche per il {{ $nuovo }}.</p>
            </details>
        @endif
    </div>
@endforeach
