@extends('layouts.guest')

@section('title', 'Area Soci - Accedi')
@section('brand-icon', 'bi-person-badge')
@section('heading', 'Area Soci')
@section('subheading', 'Accedi alla tua area riservata')

@section('content')
    <ul class="nav nav-tabs mb-3" id="loginTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-login" data-bs-toggle="tab" data-bs-target="#pane-login" type="button" role="tab" aria-controls="pane-login" aria-selected="true">Accedi</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-reset" data-bs-toggle="tab" data-bs-target="#pane-reset" type="button" role="tab" aria-controls="pane-reset" aria-selected="false">Password dimenticata</button>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="pane-login" role="tabpanel" aria-labelledby="tab-login">
            <form method="POST" action="{{ route('area-soci.login.attempt') }}">
                @csrf
                <div class="mb-3">
                    <label for="email" class="form-label">Email</label>
                    <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="nome@esempio.it">
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required autocomplete="current-password" placeholder="••••••••">
                </div>
                <button type="submit" class="btn-login">Accedi</button>
            </form>
            @php
                $oidc = app(\App\Services\Accesso\OidcSoci::class);
            @endphp
            @if ($oidc->daQualcheParte())
                <a href="{{ route('area-soci.oidc.entra') }}" class="btn btn-outline-secondary w-100 mt-3"><i class="bi bi-shield-lock me-2" aria-hidden="true"></i>Accedi con {{ $oidc->nome() }}</a>
            @endif
            @if (\App\Services\Accesso\PasskeySoci::daQualcheParte())
                <form method="POST" action="{{ route('area-soci.passkey.entra') }}" id="passkey-entra" class="mt-3" hidden data-origine="{{ \App\Services\Accesso\PasskeySoci::origine() }}" data-opzioni="{{ route('area-soci.passkey.entra.opzioni') }}">
                    <button type="submit" class="btn btn-outline-secondary w-100"><i class="bi bi-fingerprint me-2"></i>Accedi con passkey</button>
                    <p class="form-text mb-0" role="status"></p>
                </form>
                @push('scripts')
                    <script src="{{ asset('assets/js/passkey.js') }}"></script>
                @endpush
            @endif
            @if (\App\Services\Accesso\AccessoConLink::attivoDaQualcheParte())
                <hr>
                <form method="POST" action="{{ route('area-soci.accesso-link') }}">
                    @csrf
                    <label for="email_link" class="form-label">Oppure entra con un link via email</label>
                    <div class="input-group">
                        <input type="email" class="form-control" id="email_link" name="email" value="{{ old('email') }}" required autocomplete="username" placeholder="nome@esempio.it">
                        <button type="submit" class="btn btn-outline-secondary">Invia link</button>
                    </div>
                    <div class="form-text">Se non hai mai scelto una password, usa «Password dimenticata».</div>
                </form>
            @endif
        </div>

        <div class="tab-pane fade" id="pane-reset" role="tabpanel" aria-labelledby="tab-reset">
            <p class="text-muted small mb-3">
                Inserisci la tua email: se è registrata riceverai un link per impostare (o reimpostare) la password.
            </p>
            <form method="POST" action="{{ route('area-soci.password.email') }}">
                @csrf
                <div class="mb-3">
                    <label for="email_reset" class="form-label">Email</label>
                    <input type="email" class="form-control" id="email_reset" name="email" value="{{ old('email') }}" required autocomplete="username" placeholder="nome@esempio.it">
                </div>
                <button type="submit" class="btn-login">Invia link</button>
            </form>
        </div>
    </div>
@endsection

@section('footer')
    <a href="{{ url('/login') }}" class="login-footer-link">Sei un amministratore? Accedi al pannello</a>
@endsection
