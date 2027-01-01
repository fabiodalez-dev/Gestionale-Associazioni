<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', session('app_name', config('app.name', 'Associazione Soci Manager')))</title>
    @include('partials.aspetto-testa', ['persona' => auth()->user()])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/style.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/design-system.css') }}" rel="stylesheet">
    <meta name="theme-color" content="#0D9488">
    @include('partials.pwa')
    @stack('styles')
</head>
<body>
@include('partials.salta-contenuto')
    @auth
    <!-- Overlay sidebar per mobile -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    @endauth

    <div class="app-shell">
        @auth
            @include('layouts.sidebar')
        @endauth

        <div class="app-main">
            @auth
                @include('layouts.topbar')
            @endauth

            <!-- Contenuto principale -->
            <main class="main-content" id="mainContent" tabindex="-1">
                <div class="page-container" data-page="{{ \Illuminate\Support\Str::slug(request()->route()?->getName() ?? 'dashboard') }}">
                    @include('partials.flash')
                    @if ($entro = request()->attributes->get(\App\Http\Middleware\EnsureStaff2fa::ENTRO))
                        <div class="alert alert-warning mt-3" role="alert" data-avviso-doppio-fattore>
                            <i class="bi bi-shield-lock me-1"></i>La tua associazione chiede il doppio fattore: attivalo entro il <strong>{{ $entro }}</strong>. Dopo quel giorno potrai usare il gestionale solo dopo averlo attivato.
                            @unless (request()->routeIs('profile.show'))<a href="{{ route('profile.show') }}" class="alert-link">Attivalo ora</a>@endunless
                        </div>
                    @endif
                    @yield('content')
                </div>
            </main>
        </div>
    </div>

    <script src="{{ asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>

    <script src="{{ asset('assets/js/azioni-dichiarative.js') }}"></script>
    <script src="{{ asset('assets/js/aspetto.js') }}"></script>
    <script src="{{ asset('assets/js/main.js') }}"></script>
    <script src="{{ asset('assets/js/tabelle-schede.js') }}"></script>
    @auth
        {{-- Ricerca globale ⌘K (f.1 piano "Gestione 2" — modulo operativita) --}}
        @includeIf('operativita._global-search')
    @endauth
    @include('partials.sessione-inattiva')
    @stack('scripts')
</body>
</html>
