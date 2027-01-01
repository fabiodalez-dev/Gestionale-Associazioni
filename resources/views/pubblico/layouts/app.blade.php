{{-- Layout del frontend pubblico (/a/{slug}): brandizzato per tenant --}}
@php
    /** @var \App\Models\Associazione $associazione */
    // Dentro il sito dell'associazione: senza menu, e i link aprono la pagina intera
    $origineIncorporata = \App\Support\PaginaIncorporata::origine(request());
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @if ($origineIncorporata !== null)<base target="_top">@endif
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $associazione->nome)</title>
    @if (Route::has('pubblico.feed'))
        <link rel="alternate" type="application/rss+xml" title="{{ $associazione->nome }}: {{ __('eventi e novità') }}" href="{{ route('pubblico.feed', $associazione->slug) }}">
    @endif
    @php
        $descrizioneMeta = filled($associazione->descrizione_pubblica)
            ? \Illuminate\Support\Str::limit(strip_tags($associazione->descrizione_pubblica), 160)
            : null;
        $logoMeta = $associazione->moduli()->mostra_logo ? $associazione->logoUrl() : null;
        if (filled($logoMeta) && ! preg_match('~^https?://~i', (string) $logoMeta)) {
            $logoMeta = url($logoMeta);
        }
    @endphp
    @if ($descrizioneMeta !== null)
        <meta name="description" content="{{ $descrizioneMeta }}">
    @endif
    {{-- Anteprima social (Open Graph / Twitter): le pagine sovrascrivono le sezioni og_* --}}
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:site_name" content="{{ $associazione->nome }}">
    @hasSection('og_title')
        <meta property="og:title" content="@yield('og_title')">
    @else
        <meta property="og:title" content="@yield('title', $associazione->nome)">
    @endif
    @hasSection('og_description')
        <meta property="og:description" content="@yield('og_description')">
    @elseif ($descrizioneMeta !== null)
        <meta property="og:description" content="{{ $descrizioneMeta }}">
    @endif
    <meta property="og:url" content="@yield('canonical', url()->current())">
    @hasSection('og_image')
        <meta property="og:image" content="@yield('og_image')">
    @elseif (filled($logoMeta))
        <meta property="og:image" content="{{ $logoMeta }}">
    @endif
    <meta name="twitter:card" content="@yield('twitter_card', 'summary')">
    @stack('meta')
    {{-- URL canonico: di default la pagina senza query string (utm, fbclid, ...) --}}
    @php
        $lingueSito = \App\Services\FrontendPubblico\LinguaSito::offerte($associazione);
        // Le sezioni sono già codificate per l'HTML
        $canonico = html_entity_decode($__env->yieldContent('canonical', url()->current()), ENT_QUOTES);
        $inLingua = fn (string $lingua) => $lingua === 'it' ? $canonico : $canonico.(str_contains($canonico, '?') ? '&' : '?').'lang='.$lingua;
        // Link firmati e personali non reggono un parametro in più: da lì si torna alla home
        $cambiaLingua = fn (string $lingua) => request()->isMethod('GET') && ! request()->hasAny(['signature', 'token']) && request()->route('token') === null
            ? request()->fullUrlWithQuery(['lang' => $lingua])
            : route('pubblico.home.show', ['associazione' => $associazione->slug, 'lang' => $lingua]);
    @endphp
    <link rel="canonical" href="{{ $inLingua(app()->getLocale()) }}">
    @foreach ($lingueSito as $codice => $lingua)
        <link rel="alternate" hreflang="{{ $codice }}" href="{{ $inLingua($codice) }}">
    @endforeach
    @stack('head')
    @include('partials.aspetto-testa', ['persona' => auth('account')->user()])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/design-system.css') }}" rel="stylesheet">
    @include('partials.stile-associazione')
    <style>
        body.pubblico-body { background: var(--ds-bg); color: var(--ds-text); }
        .pubblico-navbar { background: var(--ds-surface); border-bottom: 1px solid var(--ds-border); }
        .pubblico-footer { background: var(--ds-surface); border-top: 1px solid var(--ds-border); }
        .pubblico-hero {
            background: linear-gradient(135deg, var(--ds-accent-subtle), var(--ds-surface));
            border: 1px solid var(--ds-border);
            border-radius: var(--ds-radius-lg);
        }
        .pubblico-logo { height: 36px; width: auto; object-fit: contain; }
        .evento-card { border-radius: var(--ds-radius-lg); overflow: hidden; transition: transform .15s var(--ds-ease), box-shadow .15s var(--ds-ease); }
        .evento-card:hover { transform: translateY(-2px); box-shadow: var(--ds-shadow-md); }
        .evento-card-img { height: 170px; object-fit: cover; width: 100%; }
        .evento-card-placeholder { height: 170px; background: var(--ds-accent-subtle); display: flex; align-items: center; justify-content: center; }
    </style>
    @stack('styles')
    {{-- Dati strutturati schema.org in JSON-LD (issue #40) --}}
    @stack('dati-strutturati')
</head>
<body class="pubblico-body {{ $origineIncorporata === null ? 'd-flex flex-column min-vh-100' : '' }}">

    @if ($origineIncorporata === null)
    @include('partials.salta-contenuto')
    <nav class="navbar navbar-expand-md pubblico-navbar">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="{{ route('pubblico.home.show', $associazione->slug) }}">
                @if ($associazione->moduli()->mostra_logo && filled($associazione->logoUrl()))
                    <img src="{{ $associazione->logoUrl('miniatura') }}" alt="{{ __('Logo :nome', ['nome' => $associazione->nome]) }}" class="pubblico-logo">
                @else
                    <i class="bi bi-people-fill text-primary fs-4" aria-hidden="true"></i>
                @endif
                <span class="fw-semibold">{{ $associazione->nome }}</span>
            </a>
            {{-- Fuori dal menu a scomparsa: serve prima di tutto a chi legge male --}}
            <div class="dropdown order-md-last ms-md-2 me-2 me-md-0">
                @include('partials.aspetto', ['classePulsante' => 'btn btn-outline-secondary', 'url' => auth('account')->check() ? route('pubblico.account.aspetto', $associazione->slug) : null])
            </div>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navPubblico"
                    aria-controls="navPubblico" aria-expanded="false" aria-label="{{ __('Apri il menu') }}">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navPubblico">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link {{ request()->routeIs('pubblico.eventi.*') ? 'active' : '' }}"
                           href="{{ route('pubblico.eventi.index', $associazione->slug) }}">{{ __('Eventi') }}</a>
                    </li>
                    @if (app(\App\Services\Asd\IscrizioneCorsoOnline::class)->catalogo($associazione, sito: true)->exists())
                        <li class="nav-item">
                            <a class="nav-link {{ request()->routeIs('pubblico.corsi.*') ? 'active' : '' }}"
                               href="{{ route('pubblico.corsi.index', $associazione->slug) }}">{{ __('Corsi') }}</a>
                        </li>
                    @endif
                    @if (Route::has('pubblico.novita'))
                        <li class="nav-item">
                            <a class="nav-link {{ request()->routeIs('pubblico.novita') ? 'active' : '' }}"
                               href="{{ route('pubblico.novita', $associazione->slug) }}">{{ __('Comunicazioni') }}</a>
                        </li>
                    @endif
                    @if (Route::has('pubblico.trasparenza'))
                        <li class="nav-item">
                            <a class="nav-link {{ request()->routeIs('pubblico.trasparenza') ? 'active' : '' }}"
                               href="{{ route('pubblico.trasparenza', $associazione->slug) }}">{{ __('Trasparenza') }}</a>
                        </li>
                    @endif
                    @if (Route::has('pubblico.dona.show'))
                        <li class="nav-item">
                            <a class="nav-link {{ request()->routeIs('pubblico.dona.*') ? 'active' : '' }}"
                               href="{{ route('pubblico.dona.show', $associazione->slug) }}">{{ __('Sostienici') }}</a>
                        </li>
                    @endif
                </ul>
                <div class="d-flex align-items-center gap-2 py-2 py-md-0">
                    @if ($lingueSito !== [])
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('Lingua') }}">
                                <i class="bi bi-translate me-1" aria-hidden="true"></i>{{ strtoupper(app()->getLocale()) }}
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                @foreach ($lingueSito as $codice => $lingua)
                                    <li><a class="dropdown-item {{ $codice === app()->getLocale() ? 'active' : '' }}" href="{{ $cambiaLingua($codice) }}" lang="{{ $codice }}" hreflang="{{ $codice }}" rel="nofollow" @if ($codice === app()->getLocale()) aria-current="true" @endif>{{ $lingua }}</a></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <button id="themeToggle" type="button" class="btn btn-sm btn-outline-secondary"
                            aria-label="{{ __('Cambia tema chiaro/scuro') }}" title="{{ __('Tema chiaro/scuro') }}">
                        <i class="bi bi-circle-half" aria-hidden="true"></i>
                    </button>
                    @if (auth('account')->check())
                        @php /** @var \App\Models\Account $accountLayout */ $accountLayout = auth('account')->user(); @endphp
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                                    data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-person-circle me-1" aria-hidden="true"></i>{{ $accountLayout->nome_completo }}
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                @if (Route::has('pubblico.account.dashboard'))
                                    <li>
                                        <a class="dropdown-item" href="{{ route('pubblico.account.dashboard', $associazione->slug) }}">
                                            <i class="bi bi-speedometer2 me-2" aria-hidden="true"></i>{{ __('Area riservata') }}
                                        </a>
                                    </li>
                                    <li><hr class="dropdown-divider"></li>
                                @endif
                                <li>
                                    <form method="POST" action="{{ route('pubblico.logout', $associazione->slug) }}">
                                        @csrf
                                        <button type="submit" class="dropdown-item">
                                            <i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>{{ __('Esci') }}
                                        </button>
                                    </form>
                                </li>
                            </ul>
                        </div>
                    @else
                        <a href="{{ route('pubblico.login', $associazione->slug) }}" class="btn btn-sm btn-outline-secondary">{{ __('Accedi') }}</a>
                        <a href="{{ route('pubblico.registrazione', $associazione->slug) }}" class="btn btn-sm btn-primary">{{ __('Registrati') }}</a>
                    @endif
                </div>
            </div>
        </div>
    </nav>
    @endif

    <main id="mainContent" tabindex="-1" class="flex-grow-1 {{ $origineIncorporata === null ? 'py-4' : 'py-2' }}">
        <div class="container">
            @include('partials.flash')
            @if (session('status'))
                <div class="alert alert-info mt-3" role="alert">{{ session('status') }}</div>
            @endif
            @yield('content')
        </div>
    </main>

    @if ($origineIncorporata !== null)
    <footer class="container pb-2 small text-end">@if ($accessibilita = $associazione->moduli()->dichiarazione_accessibilita) <a href="{{ $accessibilita }}" class="link-secondary me-2" rel="noopener">{{ __('Dichiarazione di accessibilità') }}</a>@endif<a href="{{ route('privacy-policy.show', $associazione->id) }}" class="link-secondary">{{ __('Informativa sulla privacy') }}</a></footer>
    @else
    <footer class="pubblico-footer py-4 mt-4">
        <div class="container d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 small text-muted">
            <span>&copy; {{ \App\Support\OraItaliana::oggi()->year }} {{ $associazione->nome }}</span>
            @if (\App\Models\Convenzione::allTenants()->where('associazione_id', $associazione->id)->where('sul_sito', true)->valide()->exists())<a href="{{ route('pubblico.convenzioni', $associazione->slug) }}" class="link-secondary">{{ __('Convenzioni') }}</a>@endif
            @if (\App\Models\Mansione::allTenants()->where('associazione_id', $associazione->id)->where('pubblica', true)->exists())<a href="{{ route('pubblico.volontariato.index', $associazione->slug) }}" class="link-secondary">{{ __('Diventa volontario') }}</a>@endif
            @if ($associazione->asd()->attiva && \App\Models\ResponsabileSafeguarding::inCarica($associazione->id))<a href="{{ route('pubblico.safeguarding.show', $associazione->slug) }}" class="link-secondary">{{ __('Safeguarding') }}</a>@endif
            @if ($accessibilita = $associazione->moduli()->dichiarazione_accessibilita)<a href="{{ $accessibilita }}" class="link-secondary" rel="noopener">{{ __('Dichiarazione di accessibilità') }}</a>@endif
            <a href="{{ route('privacy-policy.show', $associazione->id) }}" class="link-secondary">{{ __('Informativa sulla privacy') }}</a>
        </div>
    </footer>
    @endif

    <script src="{{ asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>

    <script src="{{ asset('assets/js/azioni-dichiarative.js') }}"></script>
    <script src="{{ asset('assets/js/aspetto.js') }}"></script>
    <script src="{{ asset('assets/js/tabelle-schede.js') }}"></script>
    <script @cspNonce>
        // Toggle tema chiaro/scuro (stessa chiave localStorage dell'app)
        var tema = document.getElementById('themeToggle');
        if (tema) tema.addEventListener('click', function () {
            var html = document.documentElement;
            var next = html.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
            html.setAttribute('data-bs-theme', next);
            localStorage.setItem('theme', next);
        });
    </script>
    @includeWhen($origineIncorporata !== null, 'pubblico.layouts._incorporata')
    @include('partials.sessione-inattiva')
    @stack('scripts')
</body>
</html>
