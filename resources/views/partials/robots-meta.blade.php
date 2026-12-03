{{-- Meta robots: $robotsNoIndex è condiviso dal middleware RobotsNoIndex (false sulle sole pagine indicizzabili) --}}
@if ($robotsNoIndex ?? false)
    <meta name="robots" content="{{ \App\Http\Middleware\RobotsNoIndex::VALORE }}">
@endif
