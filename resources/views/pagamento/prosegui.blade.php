<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('Vai al pagamento') }}</title>
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5 text-center">
    <h1 class="h4">{{ __('Ti portiamo alla pagina di pagamento') }}</h1>
    <p>{{ __('Se la pagina non cambia da sola, premi il pulsante.') }}</p>
    <a href="{{ $prosegui }}" id="prosegui" class="btn btn-primary btn-lg" data-verso-pagamento>{{ __('Vai al pagamento') }}</a>
</main>
<script @cspNonce>location.replace(document.getElementById('prosegui').href);</script>
</body>
</html>
