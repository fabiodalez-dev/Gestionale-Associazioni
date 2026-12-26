{{-- «Da pagare»: scelta delle quote per un pagamento unico. La stessa pagina per il socio e per l'account --}}
@extends($layout)

@section('title', __('Da pagare'))

@section('content')
    <h1 class="h3 mb-4 {{ $account === null ? 'pt-3' : '' }}">{{ __('Da pagare') }}</h1>
    @includeWhen($account !== null, 'pubblico.account._nav')
    @if (session('checkout_error'))
        <div class="alert alert-warning" role="alert">{{ session('checkout_error') }}</div>
    @endif

    @if ($quote->isEmpty())
        <p class="text-muted">{{ __('Non ci sono quote da pagare online.') }}</p>
    @else
        <p>{{ __('Scegli le quote da pagare insieme. Ognuna avrà la sua ricevuta.') }}</p>
        <form method="POST" action="{{ $indirizzo('store') }}" class="card" data-scelta-quote>
            @csrf
            <ul class="list-group list-group-flush">
                @foreach ($quote as $quota)
                    <li class="list-group-item">
                        <label class="d-flex align-items-center gap-3 py-2 mb-0" for="quota-{{ $quota->id }}">
                            <input type="checkbox" class="form-check-input m-0 flex-shrink-0" id="quota-{{ $quota->id }}" name="quote[]" value="{{ $quota->id }}"
                                   data-importo="{{ (int) round((float) $quota->importo * 100) }}" @checked($quote->count() <= \App\Services\Pagamenti\PagamentiCumulativi::MASSIMO)>
                            <span class="flex-grow-1">
                                <span class="d-block">{{ $quota->tipo }} {{ $quota->annoScritto() }}</span>
                                <span class="d-block small text-muted">{{ $quota->socio?->nome_completo }} · {{ __('scade il :data', ['data' => $quota->data_scadenza?->format('d/m/Y') ?? '—']) }}</span>
                            </span>
                            <strong class="text-nowrap">€ {{ number_format((float) $quota->importo, 2, ',', '.') }}</strong>
                        </label>
                    </li>
                @endforeach
            </ul>
            <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>{{ __('Totale') }}: <strong>€ <span data-totale>{{ number_format((float) $quote->sum('importo'), 2, ',', '') }}</span></strong></div>
                <button type="submit" class="btn btn-primary" data-paga>{{ __('Paga insieme') }}</button>
            </div>
        </form>
        <p class="small text-muted mt-3">{{ __('Qui trovi solo le quote con il pagamento online attivo. Per una quota sola usa «Paga ora».') }}</p>
        @include('quote.partials.totale-scelte')
    @endif
@endsection
