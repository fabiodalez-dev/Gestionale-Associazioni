{{-- Pagina dei soci aperta da un link ricevuto per email, senza accesso. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') — {{ $associazione->nome }}</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    @include('partials.stile-associazione')
</head>
<body class="bg-body-tertiary">
    <main class="container py-4" style="max-width: 860px">
        <p class="text-muted mb-1">{{ $associazione->nome }}</p>
        <h1 class="h3">@yield('title')</h1>
        @include('partials.flash')
        @yield('content')
    </main>
</body>
</html>
