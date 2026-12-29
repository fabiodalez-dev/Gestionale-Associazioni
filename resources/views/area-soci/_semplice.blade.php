{{-- Vista semplice: quattro pulsanti grandi e i contatti dell'associazione --}}
<nav class="semplice-griglia mb-4" aria-label="{{ __('Le cose principali') }}">
    @foreach ($pulsanti as $pulsante)
        <a class="semplice-pulsante" href="{{ $pulsante['url'] }}">
            <i class="bi {{ $pulsante['icona'] }}" aria-hidden="true"></i>
            <span>{{ $pulsante['etichetta'] }}
                @if ($pulsante['rotta'] === 'area-soci.quote')
                    <small>{{ $daPagare > 0 ? '€ '.number_format($daPagare, 2, ',', '.') : __('Sei in regola') }}</small>
                @endif
            </span>
        </a>
    @endforeach
</nav>

<div class="card mb-4" id="aiuto">
    <div class="card-body">
        <h2 class="h4">{{ __('Chiedi aiuto') }}</h2>
        <p class="mb-3">{{ __('Per qualsiasi dubbio chiama o scrivi alla segreteria.') }}</p>
        <div class="d-flex flex-wrap gap-2">
            @if (filled($associazione?->telefono))
                <a class="btn btn-lg btn-primary" href="tel:{{ preg_replace('/[^+0-9]/', '', $associazione->telefono) }}"><i class="bi bi-telephone me-2" aria-hidden="true"></i>{{ $associazione->telefono }}</a>
            @endif
            @if ($associazione?->impostazioni(\App\Settings\SegreteriaSettings::class)->attiva && auth('socio')->user()?->partecipaAllaVitaSociale())
                <a class="btn btn-lg btn-outline-primary" href="{{ route('area-soci.segreteria') }}"><i class="bi bi-chat-left-text me-2" aria-hidden="true"></i>{{ __('Scrivi alla segreteria') }}</a>
            @endif
            @if (filled($associazione?->email))
                <a class="btn btn-lg btn-outline-secondary" href="mailto:{{ $associazione->email }}"><i class="bi bi-envelope me-2" aria-hidden="true"></i>{{ __('Scrivi una email') }}</a>
            @endif
        </div>
        @if (filled($associazione?->indirizzo))
            <p class="mt-3 mb-0"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>{{ $associazione->indirizzo }}{{ filled($associazione->citta) ? ', '.$associazione->citta : '' }}</p>
        @endif
    </div>
</div>
