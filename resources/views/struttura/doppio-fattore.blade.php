@extends('layouts.app')

@section('title', 'Azzera doppio fattore')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-shield-x me-2"></i>Azzera doppio fattore</h1>
</div>

<div class="card" style="max-width: 44rem">
    <div class="card-body">
        <p>Togli la verifica in due passaggi a <strong>{{ $utente->nome_completo }}</strong> ({{ $utente->email }}), che ha perso il telefono e i codici di recupero.</p>
        <div class="alert alert-warning">
            <strong>Prima accertati che la richiesta sia sua</strong>, di persona o con una telefonata a un numero che conosci già. Un'email o un messaggio non bastano: è così che si rubano gli account.
        </div>
        <ul>
            <li>Esce da tutti i dispositivi e i suoi token API personali e l'indirizzo del suo calendario smettono di funzionare.</li>
            <li>Entra di nuovo senza codice, e riattiva il doppio fattore dal suo profilo.</li>
            <li>Riceve un'email con il tuo nome. L'operazione resta nel registro delle attività.</li>
        </ul>
        @if ($puoConfermare)
        <form method="POST" action="{{ route('doppio-fattore.azzera', $utente) }}">
            @csrf
            @method('DELETE')
            @include('struttura.esportazione._conferma', ['id' => 'azzera', 'privilegi' => true])
            @foreach (['password', 'codice'] as $campo)
                @error($campo)<div class="text-danger small mt-2">{{ $message }}</div>@enderror
            @endforeach
            <div class="mt-3">
                <button type="submit" class="btn btn-danger">Azzera doppio fattore</button>
                <a href="{{ route($elenco) }}" class="btn btn-secondary">Annulla</a>
            </div>
        </form>
        @else
            <div class="alert alert-warning">Per azzerarlo serve la tua verifica in due passaggi: <a href="{{ route('profile.show') }}">attivala dal tuo profilo</a>.</div>
            <a href="{{ route($elenco) }}" class="btn btn-secondary">Torna all'elenco</a>
        @endif
    </div>
</div>
@endsection
