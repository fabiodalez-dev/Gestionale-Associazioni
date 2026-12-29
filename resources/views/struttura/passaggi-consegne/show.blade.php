@extends('layouts.app')

@section('title', 'Passaggio di consegne di '.$passaggio->persona)

@section('content')
@php($aperto = ! $passaggio->chiuso())
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0 text-break">Consegne di {{ $passaggio->persona }}</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('passaggi-consegne.pdf', $passaggio) }}" class="btn btn-{{ $aperto ? 'outline-primary' : 'primary' }}">{{ $aperto ? 'Bozza in PDF' : 'Verbale in PDF' }}</a>
        <a href="{{ route('passaggi-consegne.index') }}" class="btn btn-outline-secondary">Torna ai passaggi</a>
    </div>
</div>
@if ($errors->any())<div class="alert alert-danger" role="alert">@foreach ($errors->all() as $errore)<div>{{ $errore }}</div>@endforeach</div>@endif
<p>
    {{ $passaggio->incarico ? $passaggio->incarico.' · ' : '' }}passaggio del {{ $passaggio->data->format('d/m/Y') }}
    @if (! $aperto) <span class="badge text-bg-success">Chiuso il {{ $passaggio->chiuso_il?->timezone('Europe/Rome')->format('d/m/Y') }} da {{ $passaggio->chiuso_da }}</span>
    @elseif ($mancano > 0) <span class="badge text-bg-warning">{{ $mancano === 1 ? 'Manca una voce' : 'Mancano '.$mancano.' voci' }}</span>
    @else <span class="badge text-bg-success">Tutto fatto: si può chiudere</span> @endif
</p>
@if ($passaggio->note)<p class="text-break">{!! nl2br(e($passaggio->note)) !!}</p>@endif

@if ($aperto)
    {{-- Vuoto: caselle e bottone stanno nelle schede sotto e lo richiamano con l'attributo form --}}
    <form method="POST" action="{{ route('passaggi-consegne.passa', $passaggio) }}" id="passa">@csrf</form>
@endif

@forelse ($voci as $tipo => $righe)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">{{ \App\Models\VocePassaggioConsegne::TIPI[$tipo] ?? $tipo }}</h2></div>
        <ul class="list-group list-group-flush">
            @foreach ($righe as $v)
                <li class="list-group-item">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div class="d-flex gap-2">
                            @if ($aperto && $v->esito === 'da_fare' && in_array($tipo, $passabili, true))
                                <input class="form-check-input flex-shrink-0" type="checkbox" form="passa" name="voci[]" value="{{ $v->id }}" aria-label="Da passare: {{ $v->titolo }}" @checked(in_array($v->id, (array) old('voci', []), true))>
                            @endif
                            <div>
                                <div class="text-break">@if ($url = $collegamenti[$v->id])<a href="{{ $url }}">{{ $v->titolo }}</a>@else{{ $v->titolo }}@endif</div>
                                @if ($v->dettaglio)<div class="text-muted">{{ $v->dettaglio }}</div>@endif
                                @if ($v->nota)<div class="text-break">{{ $v->nota }}</div>@endif
                            </div>
                        </div>
                        <span class="badge align-self-start text-bg-{{ $v->esito === 'da_fare' ? 'warning' : ($v->esito === 'non_serve' ? 'secondary' : 'success') }}">{{ $v->esito === 'passata' ? 'Passata a '.$v->passata_a : \App\Models\VocePassaggioConsegne::ESITI[$v->esito] ?? $v->esito }}</span>
                    </div>
                    @if ($aperto && $tipo === 'accesso' && $v->esito === 'da_fare')
                        @if ($puoTogliereAccesso)
                            <form method="POST" action="{{ route('passaggi-consegne.accesso', $passaggio) }}" class="border rounded p-3 mt-2">
                                @csrf
                                <div class="d-flex flex-wrap align-items-end gap-3">
                                    <div>
                                        <label class="form-label" for="fino">Ultimo giorno di accesso</label>
                                        <input type="date" class="form-control" id="fino" name="fino" value="{{ old('fino', now('Europe/Rome')->toDateString()) }}" min="{{ now('Europe/Rome')->toDateString() }}" required>
                                    </div>
                                    <button type="submit" class="btn btn-outline-danger">Fai finire l'accesso</button>
                                </div>
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" id="conferma" name="conferma" value="1" required>
                                    <label class="form-check-label" for="conferma">Confermo: dal giorno dopo {{ $passaggio->persona }} non entra più nel gestionale.</label>
                                </div>
                            </form>
                        @else
                            <p class="form-text mb-0">{{ $utente?->isOperatore() ? 'L\'accesso lo toglie un amministratore dell\'associazione.' : 'È un amministratore: il suo accesso lo cambia chi gestisce la piattaforma.' }} Quando è fatto, segnalo qui.</p>
                        @endif
                    @endif
                    @if ($aperto && $v->esito !== 'passata')
                        <form method="POST" action="{{ route('passaggi-consegne.voci.update', [$passaggio, $v->id]) }}" class="d-flex flex-wrap gap-2 mt-2">
                            @csrf
                            @method('PUT')
                            @if ($v->esito === 'da_fare')
                                <input type="text" class="form-control form-control-sm w-auto flex-grow-1" name="nota" maxlength="500" placeholder="Nota per il verbale (facoltativa)" aria-label="Nota per il verbale: {{ $v->titolo }}">
                                <button type="submit" name="esito" value="fatta" class="btn btn-sm btn-outline-success">Fatta</button>
                                <button type="submit" name="esito" value="non_serve" class="btn btn-sm btn-outline-secondary">Non serve</button>
                            @else
                                <button type="submit" name="esito" value="da_fare" class="btn btn-sm btn-outline-secondary">Riporta da fare</button>
                            @endif
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@empty
    <p class="text-muted">Nel gestionale non risulta niente a suo nome. Aggiungi qui sotto ciò che va consegnato.</p>
@endforelse

@if ($aperto)
    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Passa le voci spuntate</h2>
        <div class="d-flex flex-wrap align-items-end gap-2">
            <div class="flex-grow-1">
                <label class="form-label" for="a">A chi</label>
                <select class="form-select" id="a" name="a" form="passa" required>
                    <option value="">Scegli una persona</option>
                    @foreach ($riceventi as $u)<option value="{{ $u->id }}" @selected(old('a') === $u->id)>{{ $u->nome_completo }}</option>@endforeach
                </select>
            </div>
            <button type="submit" form="passa" class="btn btn-primary">Passa</button>
        </div>
        <div class="form-text">Da subito risultano a suo nome. Non partono avvisi: diglielo tu.</div>
    </div></div>
    <form method="POST" action="{{ route('passaggi-consegne.voci.store', $passaggio) }}" class="card mb-3"><div class="card-body">
        @csrf
        <h2 class="h6">Aggiungi una cosa da consegnare</h2>
        <div class="row g-2 align-items-end">
            <div class="col-md-5"><label class="form-label" for="titolo">Cosa</label><input type="text" class="form-control" id="titolo" name="titolo" maxlength="255" value="{{ old('titolo') }}" placeholder="es. chiavi della sede" required></div>
            <div class="col-md-5"><label class="form-label" for="dettaglio">Dettaglio (facoltativo)</label><input type="text" class="form-control" id="dettaglio" name="dettaglio" maxlength="255" value="{{ old('dettaglio') }}"></div>
            <div class="col-md-2"><button type="submit" class="btn btn-outline-primary w-100">Aggiungi</button></div>
        </div>
    </div></form>
    <div class="d-flex flex-wrap gap-2 mb-4">
        <form method="POST" action="{{ route('passaggi-consegne.chiudi', $passaggio) }}" data-conferma="Chiudere il passaggio? Dopo la lista non cambia più.">@csrf<button type="submit" class="btn btn-success" @disabled($mancano > 0)>Chiudi e prepara il verbale</button></form>
        <form method="POST" action="{{ route('passaggi-consegne.aggiorna', $passaggio) }}">@csrf<button type="submit" class="btn btn-outline-primary">Aggiorna elenco</button></form>
    </div>
@endif
@can('delete', $passaggio)
<form method="POST" action="{{ route('passaggi-consegne.destroy', $passaggio) }}" data-conferma="Eliminare questo passaggio con tutta la lista? Ciò che è già passato non torna indietro.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina passaggio</button></form>
@endcan
@endsection
