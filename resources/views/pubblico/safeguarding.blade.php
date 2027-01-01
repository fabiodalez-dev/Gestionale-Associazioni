@extends('pubblico.layouts.app')

@section('title', __('Safeguarding — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-3">{{ __('Safeguarding') }}</h1>
    @if ($responsabile)
    <p>{{ __('Chi subisce o vede abusi, violenze, molestie o discriminazioni può rivolgersi a') }} <strong>{{ $responsabile->nome }}</strong>, {{ __('responsabile contro abusi, violenze e discriminazioni:') }}
        <a href="mailto:{{ $responsabile->email }}">{{ $responsabile->email }}</a>@if ($responsabile->telefono), {{ $responsabile->telefono }}@endif. {{ __('In caso di pericolo immediato chiama il 112.') }}</p>
    @else
    <p>{{ __('In questo momento non c\'è un responsabile in carica. Se hai già inviato una segnalazione puoi leggere qui la risposta. In caso di pericolo immediato chiama il 112.') }}</p>
    @endif

    @if (session('codice'))
        <div class="alert alert-success"><p class="mb-1">{{ __('Segnalazione inviata. Con questo codice puoi leggere la risposta: annotalo ora, non si può recuperare.') }}</p><p class="h4 mb-0 user-select-all">{{ session('codice') }}</p></div>
    @endif
    @if ($segnalazione === false)
        <div class="alert alert-warning">{{ __('Nessuna segnalazione con questo codice.') }}</div>
    @elseif ($segnalazione)
        <div class="card mb-4"><div class="card-body">
            <h2 class="h5">{{ __('La tua segnalazione del :data', ['data' => \App\Support\OraItaliana::di($segnalazione->created_at)?->format('d/m/Y')]) }}</h2>
            <p>{{ __('Stato: :stato.', ['stato' => __(\App\Models\SegnalazioneSafeguarding::STATI[$segnalazione->stato] ?? '')]) }}</p>
            <p class="mb-0" style="white-space: pre-line">{{ $segnalazione->risposta ?: __('Non c\'è ancora una risposta.') }}</p>
        </div></div>
    @endif

    @if ($documenti->isNotEmpty())
        <h2 class="h5">{{ __('Documenti') }}</h2>
        <ul>
            @foreach ($documenti as $documento)
                <li>{{ __(':tipo, adottato il :data', ['tipo' => __(\App\Models\DocumentoSafeguarding::TIPI[$documento->tipo] ?? ''), 'data' => $documento->adottato_il->format('d/m/Y')]) }}
                    @foreach ($documento->getMedia(\App\Models\DocumentoSafeguarding::COLLEZIONE_ALLEGATI) as $file)
                        <a href="{{ route('pubblico.safeguarding.documento', [$associazione->slug, $documento, $file->id]) }}">{{ __('Scarica') }}</a>
                    @endforeach</li>
            @endforeach
        </ul>
    @endif

    @if ($responsabile?->utente_id)
        <div class="card mb-4"><div class="card-body">
            <h2 class="h5">{{ __('Invia una segnalazione riservata') }}</h2>
            <p>{{ __('La legge solo il responsabile. Puoi restare anonimo: non scrivere il contatto.') }}</p>
            <form method="POST" action="{{ route('pubblico.safeguarding.store', $associazione->slug) }}">
                @csrf
                <x-honeypot />
                <div class="mb-3"><label class="form-label" for="testo">{{ __('Che cosa è successo *') }}</label><textarea class="form-control" id="testo" name="testo" rows="6" minlength="20" maxlength="10000" required>{{ old('testo') }}</textarea></div>
                <div class="mb-3"><label class="form-label" for="contatto">{{ __('Come ricontattarti') }}</label><input type="text" class="form-control" id="contatto" name="contatto" maxlength="255" value="{{ old('contatto') }}"></div>
                <button type="submit" class="btn btn-primary">{{ __('Invia') }}</button>
            </form>
        </div></div>
    @endif
        <form method="POST" action="{{ route('pubblico.safeguarding.segui', $associazione->slug) }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-auto"><label class="form-label" for="codice">{{ __('Hai già un codice?') }}</label><input type="text" class="form-control" id="codice" name="codice" maxlength="40" required autocomplete="off"></div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-secondary">{{ __('Leggi la risposta') }}</button></div>
        </form>
@endsection
