@extends('pubblico.layouts.app')

@section('title', __('Esito donazione — ').$associazione->nome)

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card shadow-sm text-center">
                <div class="card-body p-5">
                    @if ($donazione->isPagata())
                        <i class="bi bi-check-circle-fill text-success" style="font-size: 3rem;"></i>
                        <h1 class="h4 fw-bold mt-3">{{ __('Grazie di cuore!') }}</h1>
                        <p class="text-muted">
                            {{ __('La tua donazione di') }}
                            <strong>&euro; {{ number_format((float) $donazione->importo, 2, ',', '.') }}</strong>
                            {{ __('a favore di :nome è andata a buon fine.', ['nome' => $associazione->nome]) }}
                        </p>
                        @if (filled($donazione->donatore_email))
                            <p class="text-muted small">{{ __('Riceverai la ricevuta all\'indirizzo :donatore_email.', ['donatore_email' => $donazione->donatore_email]) }}</p>
                        @endif
                    @elseif ($annullata)
                        <i class="bi bi-x-circle text-secondary" style="font-size: 3rem;"></i>
                        <h1 class="h4 fw-bold mt-3">{{ __('Donazione annullata') }}</h1>
                        <p class="text-muted">
                            {{ __('Il pagamento non è stato completato. Se vuoi, puoi riprovare quando preferisci.') }}
                        </p>
                        <a href="{{ route('pubblico.dona.show', array_filter(['associazione' => $associazione->slug, 'ritorno' => $ritorno])) }}" class="btn btn-primary mt-2">
                            <i class="bi bi-heart me-1"></i>{{ __('Riprova a donare') }}
                        </a>
                    @else
                        <i class="bi bi-hourglass-split text-warning" style="font-size: 3rem;"></i>
                        <h1 class="h4 fw-bold mt-3">{{ __('Pagamento in elaborazione') }}</h1>
                        <p class="text-muted">
                            {{ __('Stiamo attendendo la conferma del pagamento dal circuito. Riceverai la ricevuta via email appena la donazione sarà registrata.') }}
                        </p>
                    @endif

                    <div class="mt-4 d-flex flex-wrap justify-content-center gap-2">
                        @include('pubblico._torna-al-sito', ['classe' => $annullata && ! $donazione->isPagata() ? 'btn-outline-secondary' : 'btn-primary'])
                        <a href="{{ route('pubblico.home.show', $associazione->slug) }}" class="btn btn-outline-secondary">
                            <i class="bi bi-house me-1"></i>{{ __('Torna alla home') }}
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
