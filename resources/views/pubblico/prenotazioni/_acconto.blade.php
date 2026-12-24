{{-- Cosa si sta pagando quando l'evento chiede acconto e saldo. Parametro: $prenotazione --}}
@php $parti = $prenotazione->pagamenti->keyBy('tipo'); $dovuto = $prenotazione->pagamentoDovuto(); @endphp
@if ($dovuto !== null && $parti->has('saldo'))
    <p class="small mt-2 mb-0">
        @if ($dovuto->tipo === 'acconto')
            <strong>{{ __('Acconto') }}</strong>. {{ __('Il saldo di € :importo va pagato entro il :data.', ['importo' => number_format((float) $parti['saldo']->importo, 2, ',', '.'), 'data' => $parti['saldo']->entro?->format('d/m/Y')]) }}
            {{ $dovuto->rimborsabile ? '' : __('L\'acconto non è rimborsabile se annulli tu.') }}
        @else
            <strong>{{ __('Saldo') }}</strong>. {{ $dovuto->inRitardo() ? __('Andava pagato entro il :data.', ['data' => $dovuto->entro?->format('d/m/Y')]) : __('Da pagare entro il :data.', ['data' => $dovuto->entro?->format('d/m/Y')]) }}
        @endif
    </p>
@endif
