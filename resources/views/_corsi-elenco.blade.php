{{-- Corsi e iscrizioni in corso, per il sito e per l'area soci. $link: Corso → url --}}
@if ($mie->isNotEmpty())
    <h2 class="h5">{{ __('Le mie iscrizioni') }}</h2>
    <ul class="list-group mb-4">
        @foreach ($mie as $iscrizione)
            <li class="list-group-item d-flex justify-content-between flex-wrap gap-2">
                <span>{{ $iscrizione->corso->nome ?? '—' }}<span class="d-block small text-muted">{{ $iscrizione->socio?->nome }} {{ $iscrizione->socio?->cognome }}</span></span>
                <span class="text-end">
                    {{ __($iscrizione->etichettaStato()) }}
                    @if ($iscrizione->daPagareEntro())
                        <span class="d-block small text-danger">{{ __('Da pagare entro il') }} {{ $iscrizione->daPagareEntro()->format('d/m/Y') }}</span>
                    @endif
                </span>
            </li>
        @endforeach
    </ul>
@endif
<div class="row g-3">
    @foreach ($corsi as $corso)
        <div class="col-md-6 col-lg-4">
            <div class="card h-100"><div class="card-body d-flex flex-column">
                <h2 class="h5">{{ $corso->nome }}</h2>
                <p class="small text-muted mb-2">
                    @if ($corso->disciplina){{ $corso->disciplina }}<br>@endif
                    @if ($corso->data_inizio){{ $corso->data_inizio->format('d/m/Y') }}{{ $corso->data_fine ? ' – '.$corso->data_fine->format('d/m/Y') : '' }}<br>@endif
                    @if ($corso->eta_min !== null || $corso->eta_max !== null){{ __('Età') }}: {{ $corso->eta_min ?? 0 }}{{ $corso->eta_max !== null ? '–'.$corso->eta_max : '+' }}@endif
                </p>
                <a href="{{ $link($corso) }}" class="btn btn-outline-primary btn-sm mt-auto align-self-start stretched-link">{{ __('Vedi il corso') }}</a>
            </div></div>
        </div>
    @endforeach
</div>
