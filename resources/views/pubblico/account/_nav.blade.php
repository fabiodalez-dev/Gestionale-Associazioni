{{-- Navigazione dell'area riservata account (pills, responsive) --}}
@php
    /** @var \App\Models\Associazione $associazione */
    /** @var \App\Models\Account $account */
    $account ??= auth('account')->user();
@endphp
<ul class="nav nav-pills flex-nowrap overflow-auto gap-1 mb-4 pb-1">
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.dashboard') ? 'active' : '' }}"
           href="{{ route('pubblico.account.dashboard', $associazione->slug) }}">
            <i class="bi bi-speedometer2 me-1"></i>{{ __('Dashboard') }}
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.prenotazioni.*') ? 'active' : '' }}"
           href="{{ route('pubblico.account.prenotazioni.index', $associazione->slug) }}">
            <i class="bi bi-ticket-perforated me-1"></i>{{ __('Prenotazioni') }}
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.storico') ? 'active' : '' }}"
           href="{{ route('pubblico.account.storico', $associazione->slug) }}">
            <i class="bi bi-clock-history me-1"></i>{{ __('Storico') }}
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.profilo') ? 'active' : '' }}"
           href="{{ route('pubblico.account.profilo', $associazione->slug) }}">
            <i class="bi bi-person me-1"></i>{{ __('Profilo') }}
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.preferenze') ? 'active' : '' }}"
           href="{{ route('pubblico.account.preferenze', $associazione->slug) }}">
            <i class="bi bi-toggles me-1"></i>{{ __('Preferenze') }}
        </a>
    </li>
    @if (request()->routeIs('pubblico.account.tutele.*') || ($account instanceof \App\Models\Account && \App\Models\Tutela::attivePer($account)->exists()))
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('pubblico.account.tutele.*') ? 'active' : '' }}"
               href="{{ route('pubblico.account.tutele.index', $associazione->slug) }}">
                <i class="bi bi-people me-1"></i>{{ __('Minori tutelati') }}
            </a>
        </li>
    @endif
    @if (request()->routeIs('pubblico.account.da-pagare.*') || ($account instanceof \App\Models\Account && app(\App\Services\Pagamenti\PagamentiCumulativi::class)->pagabili($account)->exists()))
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('pubblico.account.da-pagare.*') ? 'active' : '' }}"
               href="{{ route('pubblico.account.da-pagare.index', $associazione->slug) }}">
                <i class="bi bi-wallet2 me-1"></i>{{ __('Da pagare') }}
            </a>
        </li>
    @endif
    @if (Route::has('pubblico.account.sondaggi'))
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('pubblico.account.sondaggi*') ? 'active' : '' }}"
               href="{{ route('pubblico.account.sondaggi', $associazione->slug) }}">
                <i class="bi bi-bar-chart me-1"></i>{{ __('Sondaggi') }}
            </a>
        </li>
    @endif
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('pubblico.account.privacy') ? 'active' : '' }}"
           href="{{ route('pubblico.account.privacy', $associazione->slug) }}">
            <i class="bi bi-shield-lock me-1"></i>{{ __('Privacy') }}
        </a>
    </li>
    @if ($account->socio_id !== null)
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('pubblico.account.tessera') ? 'active' : '' }}"
               href="{{ route('pubblico.account.tessera', $associazione->slug) }}">
                <i class="bi bi-card-heading me-1"></i>{{ __('Tessera & quote') }}
            </a>
        </li>
        @if ($account->socio?->partecipaAllaVitaSociale())
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.documenti') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.documenti', $associazione->slug) }}">
                    <i class="bi bi-folder2-open me-1"></i>{{ __('Documenti') }}
                </a>
            </li>
        @endif
        @if ($account->socio?->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\SegreteriaSettings::class)->attiva)
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.segreteria') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.segreteria', $associazione->slug) }}">
                    <i class="bi bi-chat-left-text me-1"></i>{{ __('Scrivi alla segreteria') }}
                </a>
            </li>
        @endif
        @if ($account->socio?->partecipaAllaVitaSociale() && \App\Services\EventiVita\PassaggiAuto::attivi($associazione))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.passaggi') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.passaggi', $associazione->slug) }}">
                    <i class="bi bi-car-front me-1"></i>{{ __('Passaggi in auto') }}
                </a>
            </li>
        @endif
        @if ($account->socio?->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\AppuntamentiSettings::class)->attivi)
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.appuntamenti') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.appuntamenti', $associazione->slug) }}">
                    <i class="bi bi-calendar-check me-1"></i>{{ __('Appuntamenti con la segreteria') }}
                </a>
            </li>
        @endif
        @if ($account->socio?->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\PrestitiSettings::class)->attivi)
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.prestiti') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.prestiti', $associazione->slug) }}">
                    <i class="bi bi-arrow-left-right me-1"></i>{{ __('Prestiti') }}
                </a>
            </li>
        @endif
        @if (\Illuminate\Support\Facades\Route::has('pubblico.account.modifica-dati'))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('pubblico.account.modifica-dati') ? 'active' : '' }}"
                   href="{{ route('pubblico.account.modifica-dati', $associazione->slug) }}">
                    <i class="bi bi-pencil-square me-1"></i>{{ __('Modifica dati') }}
                </a>
            </li>
        @endif
    @else
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('pubblico.account.diventa-socio') ? 'active' : '' }}"
               href="{{ route('pubblico.account.diventa-socio', $associazione->slug) }}">
                <i class="bi bi-person-heart me-1"></i>{{ __('Diventa socio') }}
            </a>
        </li>
    @endif
</ul>
