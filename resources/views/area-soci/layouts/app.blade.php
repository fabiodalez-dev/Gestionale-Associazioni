<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        /** @var \App\Models\Socio $socioLayout */
        $socioLayout = auth('socio')->user();
        $associazione = $socioLayout?->associazione;
        $inizialiAssoc = mb_strtoupper(collect(preg_split('/\s+/', trim((string) $associazione?->nome)) ?: [])->filter()->take(2)->map(fn ($p) => mb_substr($p, 0, 1))->join('')) ?: 'A';
        $inizialiSocio = mb_strtoupper(mb_substr((string) $socioLayout?->nome, 0, 1).mb_substr((string) $socioLayout?->cognome, 0, 1));
        $voce = fn (string $rotta, string|array $attiva, string $icona, string $etichetta) => \Illuminate\Support\Facades\Route::has($rotta)
            ? ['url' => route($rotta), 'attiva' => request()->routeIs($attiva), 'icona' => $icona, 'etichetta' => $etichetta]
            : null;
        $gruppi = [
            'La mia iscrizione' => array_filter([
                $voce('area-soci.dashboard', 'area-soci.dashboard', 'bi-grid-1x2', 'Panoramica'),
                $voce('area-soci.tessere', 'area-soci.tessere*', 'bi-credit-card-2-front', 'Le mie tessere'),
                $voce('area-soci.quote', 'area-soci.quote*', 'bi-wallet2', 'Le mie quote'),
                $voce('area-soci.firme', 'area-soci.firme', 'bi-pen', 'Documenti da firmare'),
                $voce('area-soci.materiale', 'area-soci.materiale*', 'bi-bag', 'Divise e materiale'),
                $voce('area-soci.prenotazioni.index', 'area-soci.prenotazioni.*', 'bi-ticket-perforated', 'Le mie prenotazioni'),
                $voce('area-soci.estratto-conto', 'area-soci.estratto-conto*', 'bi-journal-text', 'Estratto conto'),
                $voce('area-soci.profilo', 'area-soci.profilo*', 'bi-person', 'Il mio profilo'),
                $voce('area-soci.modifica-dati', 'area-soci.modifica-dati*', 'bi-pencil-square', 'Modifica i miei dati'),
            ]),
            'Vita associativa' => array_filter([
                $associazione !== null && app(\App\Services\Asd\IscrizioneCorsoOnline::class)->catalogo($associazione, sito: false)->exists()
                    ? $voce('area-soci.corsi', 'area-soci.corsi*', 'bi-calendar2-check', 'Corsi')
                    : null,
                $associazione !== null && app(\App\Services\SpaziRisorse\PrenotazioneSoci::class)->spazi($associazione)->exists()
                    ? $voce('area-soci.spazi', 'area-soci.spazi*', 'bi-door-open', 'Prenota uno spazio')
                    : null,
                // Solo per chi insegna, se l'associazione ha acceso l'area
                $socioLayout && app(\App\Services\Asd\AreaIstruttore::class)->istruttore($socioLayout) !== null
                    ? $voce('area-soci.lezioni', 'area-soci.lezioni*', 'bi-calendar2-week', 'I miei corsi')
                    : null,
                // Solo per chi è in una squadra o è stato convocato
                $socioLayout && app(\App\Services\Asd\Convocazioni::class)->riguarda($socioLayout)
                    ? $voce('area-soci.squadre', ['area-soci.squadre*', 'area-soci.convocazioni*'], 'bi-trophy', 'Convocazioni')
                    : null,
                // Solo per chi ne ha ricevuto uno
                $socioLayout && app(\App\Services\Attestati\AttestatiPartecipazione::class)->delSocio($socioLayout)->exists()
                    ? $voce('area-soci.attestati', 'area-soci.attestati*', 'bi-award', 'Attestati')
                    : null,
                $voce('area-soci.bacheca', 'area-soci.bacheca', 'bi-megaphone', 'Bacheca'),
                $voce('area-soci.convenzioni', 'area-soci.convenzioni', 'bi-percent', 'Convenzioni'),
                $voce('area-soci.assemblee', 'area-soci.assemblee*', 'bi-people', 'Assemblee'),
                $voce('area-soci.discussioni', 'area-soci.discussioni*', 'bi-chat-square-text', 'Discussioni'),
                $associazione?->impostazioni(\App\Settings\PartecipazioneSettings::class)->rubrica_attiva
                    ? $voce('area-soci.rubrica', 'area-soci.rubrica*', 'bi-person-lines-fill', 'Rubrica dei soci')
                    : null,
                $socioLayout?->partecipaAllaVitaSociale() && $associazione?->impostazioni(\App\Settings\SegreteriaSettings::class)->attiva
                    ? $voce('area-soci.segreteria', 'area-soci.segreteria*', 'bi-chat-left-text', 'Scrivi alla segreteria')
                    : null,
                $socioLayout?->partecipaAllaVitaSociale() && \App\Services\EventiVita\PassaggiAuto::attivi($associazione)
                    ? $voce('area-soci.passaggi', 'area-soci.passaggi*', 'bi-car-front', 'Passaggi in auto')
                    : null,
                $socioLayout?->partecipaAllaVitaSociale() && $associazione?->impostazioni(\App\Settings\AppuntamentiSettings::class)->attivi
                    ? $voce('area-soci.appuntamenti', 'area-soci.appuntamenti*', 'bi-calendar-check', 'Appuntamenti con la segreteria')
                    : null,
                $socioLayout?->partecipaAllaVitaSociale() && $associazione?->impostazioni(\App\Settings\PrestitiSettings::class)->attivi
                    ? $voce('area-soci.prestiti', 'area-soci.prestiti*', 'bi-arrow-left-right', 'Prestiti')
                    : null,
                $voce('area-soci.proposte', 'area-soci.proposte*', 'bi-lightbulb', 'Proposte'),
                $socioLayout?->partecipaAllaVitaSociale()
                    ? $voce('area-soci.documenti', 'area-soci.documenti', 'bi-folder2-open', 'Documenti')
                    : null,
                $voce('area-soci.manuale', 'area-soci.manuale*', 'bi-book', 'Guide'),
                // Solo per chi ricopre una carica (issue #11)
                $socioLayout?->cariche()->attive()->exists()
                    ? $voce('area-soci.dichiarazione-interessi', 'area-soci.dichiarazione-interessi*', 'bi-shield-check', 'Conflitti di interesse')
                    : null,
                $socioLayout?->isAttivo() && \App\Http\Controllers\AreaSoci\ModuliController::moduli($socioLayout)->exists()
                    ? $voce('area-soci.moduli', 'area-soci.moduli*', 'bi-ui-checks', 'Moduli')
                    : null,
                $voce('area-soci.sondaggi', 'area-soci.sondaggi*', 'bi-bar-chart', 'Sondaggi'),
                $voce('area-soci.volontariato', 'area-soci.volontariato*', 'bi-person-raised-hand', 'Volontariato'),
                $voce('area-soci.rimborsi', 'area-soci.rimborsi*', 'bi-receipt-cutoff', 'Rimborsi spese'),
            ]),
        ];
        $semplice = $socioLayout ? app(\App\Services\AreaSoci\VistaSemplice::class)->pulsanti($socioLayout) : [];
        if ($semplice !== []) {
            // Ogni voce una volta sola: «Altro» si apre da sé solo se la pagina è lì sotto
            $gruppi = array_map(fn (array $voci): array => array_filter($voci, fn (array $v): bool => ! in_array($v['url'], array_column($semplice, 'url'), true)), $gruppi);
            $altroAperto = ! request()->routeIs('area-soci.dashboard') && in_array(true, array_column(array_merge(...array_values($gruppi)), 'attiva'), true);
        }
    @endphp
    <title>@yield('title', 'Area riservata - '.($socioLayout?->nome_completo ?? 'Socio'))</title>
    @include('partials.aspetto-testa', ['persona' => $socioLayout])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/style.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/design-system.css') }}" rel="stylesheet">
    @if ($associazione)
        {{-- Colore dell'associazione anche nell'area riservata dei soci --}}
        @include('partials.stile-associazione', ['associazione' => $associazione])
    @else
        <meta name="theme-color" content="#0D9488">
    @endif
    @include('partials.pwa')
    @stack('styles')
</head>
<body class="area-soci">
@include('partials.salta-contenuto')
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="app-shell">
        <nav class="sidebar" id="mainSidebar" aria-label="Navigazione area soci">
            <div class="sidebar-inner">
                <a class="sidebar-brand" href="{{ route('area-soci.dashboard') }}">
                    @if ($associazione?->logoUrl())
                        <span class="brand-mark brand-logo"><img src="{{ $associazione->logoUrl('miniatura') }}" alt=""></span>
                    @else
                        <span class="brand-mark">{{ mb_substr($inizialiAssoc, 0, 1) }}</span>
                    @endif
                    <span class="brand-name">{{ $associazione?->nome ?? 'Area soci' }}</span>
                </a>

                <div class="tenant-card">
                    <span class="tenant-ini">{{ $inizialiSocio }}</span>
                    <span class="tenant-meta">
                        <span class="tenant-kicker d-block">Area riservata</span>
                        <span class="tenant-name d-block">{{ $socioLayout?->nome_completo }}</span>
                    </span>
                </div>

                @if ($semplice !== [])
                    <ul class="nav flex-column">
                        @foreach ($semplice as $v)
                            <li class="nav-item">
                                <a class="nav-link {{ request()->routeIs($v['rotta']) ? 'active' : '' }}" href="{{ $v['url'] }}" @if (request()->routeIs($v['rotta'])) aria-current="page" @endif>
                                    <i class="bi {{ $v['icona'] }}" aria-hidden="true"></i>{{ $v['etichetta'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <details class="semplice-altro" @if ($altroAperto) open @endif>
                        <summary>{{ __('Altro') }}</summary>
                @endif
                @foreach ($gruppi as $titolo => $voci)
                    @continue($voci === [])
                    <p class="sidebar-heading">{{ $titolo }}</p>
                    <ul class="nav flex-column">
                        @foreach ($voci as $v)
                            <li class="nav-item">
                                <a class="nav-link {{ $v['attiva'] ? 'active' : '' }}" href="{{ $v['url'] }}" @if ($v['attiva']) aria-current="page" @endif>
                                    <i class="bi {{ $v['icona'] }}" aria-hidden="true"></i>{{ $v['etichetta'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endforeach
                @if ($semplice !== [])
                    </details>
                @endif

                <div class="sidebar-footer">
                    <div class="plan-card">
                        <div class="plan-row"><span class="plan-title">Socio n. {{ $socioLayout?->numero_socio }}</span><span class="plan-count">{{ $socioLayout?->stato }}</span></div>
                        <div class="plan-note mt-1">Iscritto dal {{ $socioLayout?->data_iscrizione?->format('d/m/Y') ?? '—' }}</div>
                    </div>
                </div>
            </div>
        </nav>

        <div class="app-main">
            <header class="topbar">
                <div class="topbar-inner">
                    <button type="button" class="topbar-btn topbar-menu-btn" id="sidebarToggle" aria-label="Apri il menu">
                        <i class="bi bi-list" aria-hidden="true"></i>
                    </button>
                    <div class="topbar-title">
                        <i class="bi bi-shield-check" aria-hidden="true"></i>
                        <span>Area riservata ai soci{{ $associazione ? ' di '.$associazione->nome : '' }}</span>
                    </div>
                    <span class="topbar-sep"></span>
                    <div class="dropdown">@include('partials.aspetto', ['url' => route('area-soci.aspetto')])</div>
                    <button type="button" class="topbar-btn theme-toggle-icon" id="themeToggle" aria-label="Cambia tema chiaro/scuro" title="Tema chiaro/scuro">
                        <i class="bi bi-moon theme-label-light" aria-hidden="true"></i>
                        <i class="bi bi-sun theme-label-dark" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown">
                        <button type="button" class="topbar-user" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Menu utente">
                            <span class="avatar">{{ $inizialiSocio }}</span>
                            <span class="who">
                                <span class="who-name d-block">{{ $socioLayout?->nome_completo }}</span>
                                <span class="who-role d-block">Socio</span>
                            </span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <div class="px-2 pt-1 pb-2">
                                <div class="fw-semibold text-body">{{ $socioLayout?->nome_completo }}</div>
                                <div class="small text-muted text-truncate">{{ $socioLayout?->email }}</div>
                            </div>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item" href="{{ route('area-soci.profilo') }}"><i class="bi bi-person" aria-hidden="true"></i>Il mio profilo</a>
                            <div class="dropdown-divider"></div>
                            <form method="POST" action="{{ route('area-soci.logout') }}" class="m-0">
                                @csrf
                                <button type="submit" class="dropdown-item text-danger"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Esci</button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>

            <main class="main-content" id="mainContent" tabindex="-1">
                <div class="page-container" data-page="{{ \Illuminate\Support\Str::slug(request()->route()?->getName() ?? 'area-soci') }}">
                    @include('partials.flash')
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
    @include('partials.sessione-inattiva')
    @stack('scripts')
</body>
</html>
