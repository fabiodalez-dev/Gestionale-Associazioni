@extends('layouts.guest')

@php
    $senzaPassword = app(\App\Services\Accesso\SenzaPassword::class);
    $utente = auth()->user();
    $conPassword = ! $senzaPassword->riguarda($utente);
    $conCodice = $senzaPassword->conCodice($utente);
    $servizi = $senzaPassword->servizi($utente);
@endphp

@section('title', ($conPassword ? 'Conferma password' : 'Conferma la tua identità').' - Gestione Associazioni')
@section('brand-icon', 'bi-key-fill')
@section('heading', $conPassword ? 'Conferma la tua password' : 'Conferma la tua identità')
@section('subheading', $conPassword ? 'Per continuare è necessario confermare la password' : 'Per continuare serve sapere che sei tu')

@section('content')
    @if ($conPassword)
        <form method="POST" action="{{ route('password.confirm.store') }}">
            @csrf
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <input type="password" class="form-control" id="password" name="password" placeholder="La tua password" required autofocus autocomplete="current-password">
            </div>
            <button type="submit" class="btn-login">Conferma</button>
        </form>
    @endif

    @if ($conCodice)
        <form method="POST" action="{{ route('conferma.codice') }}">
            @csrf
            <div class="mb-3">
                <label for="codice" class="form-label">Codice dell'app di verifica</label>
                <input type="text" class="form-control" id="codice" name="codice" required autofocus autocomplete="one-time-code" maxlength="30" aria-describedby="codice-aiuto">
                <div class="form-text" id="codice-aiuto">Se non hai più il telefono, scrivi un codice di recupero.</div>
            </div>
            <button type="submit" class="btn-login">Conferma</button>
        </form>
    @endif

    @foreach ($servizi as $accesso)
        <a href="{{ route($accesso->sigla().'.conferma') }}" class="btn btn-outline-secondary w-100 mt-3 py-2"><i class="bi {{ $accesso->icona() }} me-2" aria-hidden="true"></i>Conferma con {{ $accesso->nome() }}</a>
    @endforeach

    @if (! $conPassword && ! $conCodice && $servizi === [])
        <p class="mb-0">Al momento non puoi confermare: il servizio con cui entri è spento. Chiedi a chi gestisce il gestionale.</p>
    @endif
@endsection

@section('footer')
    <a class="login-footer-link" href="{{ route('dashboard') }}">Annulla e torna alla dashboard</a>
@endsection
