@extends('layouts.app')

@section('title', 'Calendario personale - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-calendar-check me-2"></i>Calendario personale</h1>
            <p class="text-muted mb-0">Riunioni, scadenze, adempimenti, mandati e quote da incassare nel tuo calendario.</p>
        </div>
        <a href="{{ route('calendario-eventi.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-calendar3 me-1"></i>Calendario eventi
        </a>
    </div>

    <div class="row">
        <div class="col-lg-6">
            @include('eventi-vita._calendario-personale-box', [
                'tokenAttivo' => $calendarioToken,
                'urlFeed' => $calendarioUrl,
                'azioneGenera' => route('calendario-personale.genera'),
                'azioneRevoca' => route('calendario-personale.revoca'),
            ])
        </div>
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Cosa contiene</div>
                <div class="card-body small">
                    <p>Il calendario mostra solo le sezioni che puoi già vedere nel gestionale, e solo per le tue sedi se il tuo accesso è limitato:</p>
                    <ul class="mb-0">
                        <li>quote non pagate, raggruppate per data di scadenza (senza importi né nomi);</li>
                        <li>scadenze attive e adempimenti annuali non ancora completati;</li>
                        <li>fine dei mandati delle cariche (solo il ruolo);</li>
                        <li>riunioni e assemblee non annullate;</li>
                        <li>appuntamenti dei soci con la segreteria (giorno, ora e sede, senza il nome);</li>
                        <li>scadenze degli altri moduli dello scadenzario (protocollo, bandi, polizze, pratiche, fatture, privacy…), contate per giorno: i dettagli si leggono nel gestionale.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
@endsection
