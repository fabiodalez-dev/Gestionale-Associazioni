{{-- Card evento del catalogo pubblico --}}
@php
    /** @var \App\Models\Evento $evento */
    /** @var \App\Models\Associazione $associazione */
    $posti = $evento->postiDisponibili(); // best-effort (sola lettura)
    $esaurito = $posti !== null && $posti <= 0;
@endphp
<div class="card evento-card h-100 shadow-sm position-relative">
    @if (($copertina = $evento->copertina()) !== null)
        <img src="{{ $copertina }}" class="evento-card-img" alt="{{ $evento->titolo }}">
    @else
        <div class="evento-card-placeholder">
            <i class="bi bi-calendar-event display-5 text-primary"></i>
        </div>
    @endif
    <div class="card-body d-flex flex-column">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
            <h3 class="h5 card-title mb-0">{{ $evento->titolo }}</h3>
            @if ($evento->solo_soci)
                <span class="badge text-bg-warning text-nowrap" title="{{ __('Prenotabile solo dai soci attivi') }}">
                    <i class="bi bi-person-badge me-1"></i>{{ __('Riservato ai soci') }}
                </span>
            @endif
            @include('eventi._badge-cambio')
            @if ($esaurito && ! $evento->isAnnullato())
                @if ($evento->lista_attesa_attiva)
                    <span class="badge text-bg-warning text-nowrap">{{ __('Lista d\'attesa') }}</span>
                @else
                    <span class="badge text-bg-danger text-nowrap">{{ __('Esaurito') }}</span>
                @endif
            @endif
        </div>
        <p class="text-muted small mb-2">
            <i class="bi bi-calendar3 me-1"></i>{{ $evento->data_evento->format('d/m/Y H:i') }}
            @if (filled($evento->luogo))
                <span class="mx-1">&middot;</span><i class="bi bi-geo-alt me-1"></i>{{ $evento->luogo }}
            @endif
        </p>
        <p class="mb-3">
            @if ((float) $evento->prezzo > 0)
                <span class="fw-semibold">@if ($evento->tariffe_exists ?? false){{ __('da') }} @endif&euro; {{ number_format((float) $evento->prezzo, 2, ',', '.') }}</span>
            @else
                <span class="badge text-bg-success">{{ __('Gratuito') }}</span>
            @endif
            @if ($posti !== null && ! $esaurito && ! $evento->isAnnullato())
                <span class="text-muted small ms-2">{{ $posti }} {{ $posti === 1 ? __('posto rimasto') : __('posti rimasti') }}</span>
            @endif
        </p>
        <a href="{{ route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id] + \App\Support\PaginaIncorporata::versoIntera(request(), $associazione)) }}"
           class="btn btn-outline-primary btn-sm mt-auto stretched-link">{{ __('Dettagli') }}</a>
    </div>
</div>
