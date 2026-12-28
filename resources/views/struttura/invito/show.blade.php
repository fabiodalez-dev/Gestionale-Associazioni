@extends('layouts.guest')

@section('title', 'Imposta la password')
@section('heading', 'Benvenuto!')
@section('subheading', $servizi->isEmpty() ? 'Imposta la password per il tuo account amministratore' : 'Attiva il tuo account amministratore')
@section('brand-icon', 'bi-key-fill')

@section('content')
    <p class="small text-muted mb-3">
        Account: <strong>{{ $utente->email }}</strong>
        @if ($utente->associazione)
            — {{ $utente->associazione->nome }}
        @endif
    </p>
    @foreach ($servizi as $servizio)
        <a href="{{ $servizio['url'] }}" class="btn btn-outline-secondary w-100 mb-2 py-2"><i class="bi {{ $servizio['icona'] }} me-2" aria-hidden="true"></i>Collega e accedi con {{ $servizio['nome'] }}</a>
    @endforeach
    @if ($soloSso)
        <p class="small text-muted">{{ $servizi->isEmpty() ? 'Al momento non puoi attivare l\'accesso: nessun servizio è attivo. Riprova più tardi o avvisa chi ti ha invitato.' : 'Qui non servono password: entrerai sempre con questo account.' }}</p>
    @elseif ($servizi->isNotEmpty())
        <p class="small text-muted">Con il pulsante qui sopra non serve una password. In alternativa scegline una:</p>
    @endif
    @unless ($soloSso)
    <form method="POST" action="{{ url()->full() }}">
        @csrf
        <input type="email" name="email" value="{{ $utente->email }}" autocomplete="username" hidden readonly>
        @include('formello.campi', ['form' => new \App\Forms\ImpostaPasswordForm($utente, ['dati_utente' => [$utente->email, $utente->nome, $utente->cognome]])])
        <button type="submit" class="btn-login">Imposta password e attiva l'account</button>
    </form>
    @endunless
@endsection
