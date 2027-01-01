{{-- Pagamento unico di più quote: riepilogo, scelta del metodo, esito --}}
@extends($layout)

@section('title', __('Pagamento unico'))

@section('content')
    <h1 class="h3 mb-4 {{ $account === null ? 'pt-3' : '' }}">{{ __('Pagamento unico') }}</h1>
    @includeWhen($account !== null, 'pubblico.account._nav')
    @if (session('checkout_error'))
        <div class="alert alert-danger" role="alert">{{ session('checkout_error') }}</div>
    @endif

    @if ($pagamento->incassato_il !== null)
        <div class="alert alert-success" role="status">{{ __('Pagamento ricevuto il :data. Le ricevute sono nella scheda di ogni quota.', ['data' => \App\Support\OraItaliana::di($pagamento->incassato_il)?->format('d/m/Y')]) }}</div>
    @elseif ($result === 'success')
        {{-- Il ritorno dal gateway è solo informativo: conferma la notifica del gateway --}}
        <div class="alert alert-info" role="status">{{ __('Stiamo aspettando la conferma del pagamento. Riceverai un\'email: non pagare di nuovo.') }}</div>
    @elseif ($result === 'cancel')
        <div class="alert alert-warning" role="status">{{ __('Pagamento annullato. Puoi riprovare quando vuoi.') }}</div>
    @endif

    <div class="card mb-3">
        <ul class="list-group list-group-flush">
            @foreach ($pagamento->righe as $riga)
                <li class="list-group-item d-flex justify-content-between gap-3">
                    <span>
                        <span class="d-block">{{ $riga->descrizione }}</span>
                        <span class="d-block small text-muted">{{ $riga->socio?->nome_completo }}</span>
                        @if ($riga->esito === \App\Models\PagamentoCumulativoRiga::DA_VERIFICARE)
                            <span class="d-block small text-danger">{{ __('Da verificare: l\'associazione ti contatterà.') }}</span>
                        @endif
                    </span>
                    <span class="text-nowrap">{{ $valuta }} {{ number_format((float) $riga->importo, 2, ',', '.') }}</span>
                </li>
            @endforeach
            <li class="list-group-item d-flex justify-content-between fw-bold">
                <span>{{ __('Totale') }}</span>
                <span class="text-nowrap" data-totale-pagamento>{{ $valuta }} {{ number_format((float) $pagamento->importo, 2, ',', '.') }}</span>
            </li>
        </ul>
    </div>

    @if ($pagamento->incassato_il === null && $result !== 'success')
        <div class="d-grid gap-2">
            @foreach ($gateway as $nome)
                <form method="POST" action="{{ $indirizzo('checkout', $pagamento) }}">
                    @csrf
                    <input type="hidden" name="gateway" value="{{ $nome }}">
                    <button type="submit" class="btn btn-primary btn-lg w-100">{{ ['stripe' => __('Paga con carta'), 'paypal' => __('Paga con PayPal'), 'satispay' => __('Paga con Satispay')][$nome] }}</button>
                </form>
            @endforeach
        </div>
        @if ($bonifico !== null)
            <section class="border rounded p-3 mt-3" data-bonifico>
                <h2 class="h6">{{ __('Paga con bonifico') }}</h2>
                <div class="row g-3 align-items-center">
                    <dl class="col-sm-7 mb-0 small">
                        <dt>IBAN</dt><dd class="font-monospace">{{ \App\Services\Pagamenti\BonificoQuota::leggibile($bonifico['iban']) }}</dd>
                        <dt>{{ __('Intestatario') }}</dt><dd>{{ $bonifico['intestatario'] }}</dd>
                        <dt>{{ __('Causale') }}</dt><dd class="mb-0">{{ $bonifico['causale'] }}</dd>
                    </dl>
                    <div class="col-sm-5 text-center">
                        <img src="{{ $qrBonifico }}" alt="{{ __('QR del bonifico') }}" class="img-fluid bg-white" style="max-width: 180px;">
                    </div>
                </div>
                <p class="small text-muted mb-0 mt-2">{{ __('Copia la causale così com\'è: il codice all\'inizio collega il bonifico a tutte le quote. Risultano pagate quando l\'associazione riceve il bonifico.') }}</p>
            </section>
        @endif
        @if ($gateway === [] && $bonifico === null)
            <div class="alert alert-warning">{{ __('Nessun metodo di pagamento online configurato. Contatta l\'associazione.') }}</div>
        @endif
        <a href="{{ $indirizzo('index') }}" class="btn btn-outline-secondary mt-3">{{ __('Cambia scelta') }}</a>
    @endif
@endsection
