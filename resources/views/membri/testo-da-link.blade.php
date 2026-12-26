{{-- Pagina aperta dal link dell'email, senza accesso. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>{{ $versione->titolo }} — {{ $associazione->nome }}</title>
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    @include('partials.stile-associazione')
</head>
<body class="bg-body-tertiary">
    <main class="container py-4" style="max-width: 860px">
        <p class="text-muted mb-1">{{ $associazione->nome }}</p>
        <h1 class="h3">{{ $versione->titolo }}</h1>
        @if ($socio->isMinorenne()) <p>{{ __('Per :nome', ['nome' => $socio->nome_completo]) }}</p> @endif
        @include('membri._testo', ['azione' => $indirizzo])
    </main>
</body>
</html>
