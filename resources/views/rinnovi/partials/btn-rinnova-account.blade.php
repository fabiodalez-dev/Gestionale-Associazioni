{{--
    Pulsante "Rinnova per il {anno}" nell'area account del mini-sito
    pubblico (f.1 piano Vita sociale). Visibile solo per gli account
    collegati a un socio attivo senza tessera per l'anno corrente.
    Richiede $associazione e $socio in scope.
--}}
@php
    /** @var \App\Services\Rinnovi\RinnovoService $rinnovoService */
    $rinnovoService = app(\App\Services\Rinnovi\RinnovoService::class);
    $annoRinnovo = $rinnovoService->annoRinnovo($socio);
    // "2026" o, per le ASD con tesseramento a stagione, "2026/27" (issue #83)
    $etichettaRinnovo = \App\Services\Tessere\AnnoSociale::delSocio($socio)->etichetta($annoRinnovo);
@endphp

@if ($rinnovoService->puoRinnovare($socio, $annoRinnovo))
    <form method="POST" action="{{ isset($tutela) ? route('pubblico.account.tutele.rinnova', [$associazione->slug, $tutela]) : route('pubblico.account.rinnova', $associazione) }}" class="mt-3 mb-0">
        @csrf
        @if ($rinnovoService->quotaAnnoPagata($socio, $annoRinnovo))
            {{-- Quota già pagata ma tessera mancante: si emette solo la tessera --}}
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-person-badge me-1"></i>{{ __('Emetti la tessera :anno', ['anno' => $etichettaRinnovo]) }}
            </button>
            <div class="form-text">{{ __('La quota :anno risulta già pagata: la tessera viene emessa subito, senza nuovi pagamenti.', ['anno' => $etichettaRinnovo]) }}</div>
        @else
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-arrow-repeat me-1"></i>{{ __('Rinnova per il :anno', ['anno' => $etichettaRinnovo]) }}
            </button>
            <div class="form-text">{{ __('Paghi online la quota :anno e la tessera viene emessa automaticamente.', ['anno' => $etichettaRinnovo]) }}</div>
        @endif
    </form>
@endif
