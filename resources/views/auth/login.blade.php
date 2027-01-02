@extends('layouts.guest')

@section('title', 'Login - Gestione Associazioni')

@section('content')
    @if (\App\Services\Accesso\SoloSso::attivo())
        <p class="text-center mb-0">{{ app(\App\Services\Accesso\SoloSso::class)->messaggio() }}</p>
    @else
    <form method="POST" action="{{ route('login') }}">
        @csrf
        <div class="mb-3">
            <label for="email" class="form-label">Email</label>
            <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}" placeholder="nome@associazione.it" required autofocus autocomplete="username">
        </div>
        <div class="mb-3">
            <label for="password" class="form-label">Password</label>
            <input type="password" class="form-control" id="password" name="password" placeholder="La tua password" required autocomplete="current-password">
        </div>
        @unless (\App\Http\Middleware\SpegniRicordami::spento())
        <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="remember" name="remember" @checked(old('remember'))>
            <label class="form-check-label small" for="remember">Ricordami per {{ intdiv((int) config('auth.guards.web.remember'), 1440) }} giorni</label>
        </div>
        @endunless
        <div class="mb-3">
            <a class="small text-decoration-none" href="{{ route('password.request') }}">Password dimenticata?</a>
        </div>
        <button type="submit" class="btn-login">Accedi</button>
    </form>
    @endif
    @foreach (app(\App\Services\Accesso\AccessiEsterni::class)->attivi() as $accesso)
        {{-- Un link e non un modulo: la CSP blocca i moduli che finiscono su un altro sito --}}
        <a href="{{ route($accesso->sigla().'.accedi') }}" @class(['mt-3', 'btn-login d-flex align-items-center justify-content-center text-decoration-none' => \App\Services\Accesso\SoloSso::attivo(), 'btn btn-outline-secondary w-100 py-2' => ! \App\Services\Accesso\SoloSso::attivo()])><i class="bi {{ $accesso->icona() }} me-2" aria-hidden="true"></i>Accedi con {{ $accesso->nome() }}</a>
    @endforeach
@endsection

@if (\App\Models\RichiestaRegistrazione::modalita() !== 'disattivata')
    @section('footer')
        <a href="{{ route('registrazione.create') }}" class="login-footer-link">La tua associazione non è ancora iscritta? <strong>Iscrivila</strong></a>
    @endsection
@endif
