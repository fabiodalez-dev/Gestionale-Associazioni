@extends('layouts.app')

@section('title', 'Infortunio - '.session('app_name', config('app.name')))

@section('content')
@php
    $d = $sinistro->dati ?? [];
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <a class="small" href="{{ route('infortuni.index', $sinistro->exists ? ['anno' => $sinistro->accaduto_il->year] : []) }}"><i class="bi bi-arrow-left me-1"></i>Infortuni</a>
        <h1 class="h2">{{ $sinistro->exists ? $sinistro->titolo : 'Registra un infortunio' }} @if ($sinistro->exists)<span class="badge bg-secondary">{{ $sinistro->stato() }}</span>@endif</h1>
    </div>
    @if ($sinistro->exists)
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('infortuni.denuncia', $sinistro) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>Denuncia in PDF</a>
            <a href="{{ route('allegati.index', ['sinistri', $sinistro]) }}" class="btn btn-outline-secondary"><i class="bi bi-paperclip me-1"></i>Allegati</a>
            <form method="POST" action="{{ route('infortuni.destroy', $sinistro) }}" data-conferma="Eliminare la scheda e i suoi allegati? Non si recupera.">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-outline-danger">Elimina</button>
            </form>
        </div>
    @endif
</div>

<form method="POST" action="{{ $sinistro->exists ? route('infortuni.update', $sinistro) : route('infortuni.store') }}">
    @csrf
    @if ($sinistro->exists) @method('PUT') @endif
    <div class="card mb-3"><div class="card-body row g-2">
        <h2 class="h5">Il fatto</h2>
        <div class="col-md-3"><label class="form-label" for="accaduto_il">Quando *</label><input type="datetime-local" class="form-control" id="accaduto_il" name="accaduto_il" value="{{ old('accaduto_il', $sinistro->accaduto_il?->format('Y-m-d\TH:i')) }}" required></div>
        <div class="col-md-5"><label class="form-label" for="luogo">Dove *</label><input type="text" class="form-control" id="luogo" name="luogo" value="{{ old('luogo', $d['luogo'] ?? '') }}" maxlength="255" required></div>
        <div class="col-md-4"><label class="form-label" for="attivita">In quale attività</label><input type="text" class="form-control" id="attivita" name="attivita" value="{{ old('attivita', $d['attivita'] ?? '') }}" maxlength="255" placeholder="Allenamento, turno, evento"></div>
        <div class="col-12"><label class="form-label" for="descrizione">Che cosa è successo *</label><textarea class="form-control" id="descrizione" name="descrizione" rows="4" maxlength="5000" required>{{ old('descrizione', $d['descrizione'] ?? '') }}</textarea></div>
        @foreach (['lesioni' => 'Lesioni o danni', 'soccorsi' => 'Soccorsi prestati', 'testimoni' => 'Testimoni, con un recapito'] as $campo => $etichetta)
            <div class="col-md-4"><label class="form-label" for="{{ $campo }}">{{ $etichetta }}</label><textarea class="form-control" id="{{ $campo }}" name="{{ $campo }}" rows="3" maxlength="2000">{{ old($campo, $d[$campo] ?? '') }}</textarea></div>
        @endforeach
    </div></div>

    <div class="card mb-3"><div class="card-body row g-2">
        <h2 class="h5">La persona</h2>
        <div class="col-md-2"><label class="form-label" for="numero_socio">Numero socio</label><input type="text" class="form-control" id="numero_socio" name="numero_socio" value="{{ old('numero_socio', $numeroSocio) }}" maxlength="50" aria-describedby="socio-aiuto"></div>
        <div class="col-md-4"><label class="form-label" for="persona">Nome e cognome</label><input type="text" class="form-control" id="persona" name="persona" value="{{ old('persona', $d['persona'] ?? '') }}" maxlength="200"></div>
        <div class="col-md-2"><label class="form-label" for="ruolo">In qualità di</label><select class="form-select" id="ruolo" name="ruolo">@foreach (\App\Models\Sinistro::RUOLI as $codice => $nome)<option value="{{ $codice }}" @selected(old('ruolo', $d['ruolo'] ?? 'socio') === $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label" for="nato_il">Data di nascita</label><input type="date" class="form-control" id="nato_il" name="nato_il" value="{{ old('nato_il', $d['nato_il'] ?? '') }}"></div>
        <div class="col-md-2"><label class="form-label" for="recapito">Recapito</label><input type="text" class="form-control" id="recapito" name="recapito" value="{{ old('recapito', $d['recapito'] ?? '') }}" maxlength="255"></div>
        <div class="col-12 form-text" id="socio-aiuto">@can('viewAny', \App\Models\Socio::class)Con il numero socio i campi lasciati vuoti si riempiono dall'anagrafica.@else Per collegare un socio con il numero serve il permesso di vedere i soci: altrimenti scrivi nome e dati a mano.@endcan</div>
    </div></div>

    <div class="card mb-3"><div class="card-body row g-2">
        <h2 class="h5">L'assicurazione</h2>
        <div class="col-md-5"><label class="form-label" for="polizza_id">Polizza dei volontari</label><select class="form-select" id="polizza_id" name="polizza_id"><option value="">Nessuna</option>@foreach ($polizze as $p)<option value="{{ $p->id }}" @selected(old('polizza_id', $sinistro->polizza_id) === $p->id)>{{ $p->compagnia }}, n. {{ $p->numero }}, {{ $p->dal->format('d/m/Y') }} – {{ $p->al->format('d/m/Y') }}</option>@endforeach</select></div>
        <div class="col-md-4"><label class="form-label" for="copertura">Altra polizza</label><input type="text" class="form-control" id="copertura" name="copertura" value="{{ old('copertura', $d['copertura'] ?? '') }}" maxlength="200" placeholder="Per esempio quella del tesseramento"></div>
        <div class="col-md-3"><label class="form-label" for="denuncia_entro">Denunciare entro</label><input type="date" class="form-control" id="denuncia_entro" name="denuncia_entro" value="{{ old('denuncia_entro', $sinistro->denuncia_entro?->toDateString()) }}" aria-describedby="termine-aiuto"></div>
        <div class="col-12 form-text" id="termine-aiuto">Se lasci vuoto il termine si calcola dai giorni scritti nella polizza dei volontari, contati dal giorno del fatto. Controlla sempre le condizioni della polizza.</div>
        <div class="col-md-3"><label class="form-label" for="denunciato_il">Denunciato il</label><input type="date" class="form-control" id="denunciato_il" name="denunciato_il" value="{{ old('denunciato_il', $sinistro->denunciato_il?->toDateString()) }}" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}"></div>
        <div class="col-md-3"><label class="form-label" for="pratica">Numero della pratica</label><input type="text" class="form-control" id="pratica" name="pratica" value="{{ old('pratica', $d['pratica'] ?? '') }}" maxlength="100"></div>
        <div class="col-md-3"><label class="form-label" for="chiuso_il">Chiuso il</label><input type="date" class="form-control" id="chiuso_il" name="chiuso_il" value="{{ old('chiuso_il', $sinistro->chiuso_il?->toDateString()) }}" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" aria-describedby="chiuso-aiuto"></div>
        <div class="col-12"><label class="form-label" for="esito">Esito</label><textarea class="form-control" id="esito" name="esito" rows="2" maxlength="2000">{{ old('esito', $d['esito'] ?? '') }}</textarea></div>
        <div class="col-12 form-text" id="chiuso-aiuto">Chiudi la scheda anche quando la denuncia non serve. Dopo {{ \App\Models\Sinistro::ANNI_CONSERVAZIONE }} anni dalla chiusura si cancella da sola, con i file.</div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
    </div></div>
</form>

@if ($sinistro->exists)
    @if ($sinistro->protocolloValido() !== null)
        <p class="text-muted">Denuncia registrata con il protocollo {{ $sinistro->protocollo->numero_completo }}.</p>
    @else
        @can('create', \App\Models\RegistrazioneProtocollo::class)
            <form method="POST" action="{{ route('infortuni.protocollo', $sinistro) }}" class="card"><div class="card-body row g-2 align-items-end">
                @csrf
                <h2 class="h5">Protocollo della denuncia</h2>
                <div class="col-md-3"><label class="form-label" for="mezzo">Spedita con</label><select class="form-select" id="mezzo" name="mezzo">@foreach (\App\Models\RegistrazioneProtocollo::MEZZI as $codice => $nome)<option value="{{ $codice }}">{{ $nome }}</option>@endforeach</select></div>
                <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Assegna un numero</button></div>
                <div class="col-12 form-text">Nel protocollo si scrivono solo la data del fatto e la compagnia, senza il nome della persona.</div>
            </div></form>
        @endcan
    @endif
@endif
@endsection
