{{-- Ritorno al sito dell'associazione, se l'ha scritto nelle impostazioni. Parametri: $sito (App\Support\RitornoSito::per), $classe --}}
@if ($sito !== null)
    <a href="{{ $sito }}" target="_top" rel="noopener" class="btn {{ $classe ?? 'btn-primary' }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Torna al sito dell\'associazione') }}</a>
@endif
