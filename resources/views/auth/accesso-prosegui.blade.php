{{-- Senza sessione: niente layout, che usa errori e token --}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Accesso con {{ $servizio }}</title>
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5 text-center">
    <h1 class="h4">Accesso con {{ $servizio }}</h1>
    <p>Se la pagina non cambia da sola, premi il pulsante.</p>
    <a href="{{ $prosegui }}" id="prosegui" class="btn btn-primary btn-lg">Continua</a>
</main>
<script @cspNonce>location.replace(document.getElementById('prosegui').href);</script>
</body>
</html>
