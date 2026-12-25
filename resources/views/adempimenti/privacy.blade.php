@extends('layouts.app')

@section('title', 'Registri privacy')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Registri privacy</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('privacy-registri.testi') }}" class="btn btn-outline-primary">Testi e prese visione</a><a href="{{ route('privacy-registri.richieste') }}" class="btn btn-outline-primary">Richieste sui dati</a><a href="{{ route('privacy-registri.conservazione') }}" class="btn btn-outline-primary">Conservazione</a><a href="{{ route('privacy-registri.pdf') }}" class="btn btn-outline-primary">PDF dei trattamenti</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Trattamenti</h2>
    <p class="text-muted">Registro delle attività di trattamento (art. 30 GDPR).</p>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Trattamento</th><th>Interessati</th><th>Conservazione</th><th></th></tr></thead>
    <tbody>
        @forelse ($trattamenti as $t)
            <tr><td>{{ $t->nome }}<div class="small text-muted">{{ $t->base_giuridica }}</div></td><td>{{ $t->interessati }}</td><td>{{ $t->conservazione }}</td><td class="text-end text-nowrap">@can('update', $t)<a href="{{ route('privacy-registri.edit', $t) }}" class="btn btn-sm btn-outline-secondary">Modifica</a> <form method="POST" action="{{ route('privacy-registri.destroy', $t) }}" class="d-inline" data-conferma="Eliminare il trattamento dal registro?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessun trattamento.</td></tr>
        @endforelse
    </tbody>
</table></div>
    @can('create', \App\Models\TrattamentoDati::class)
        <form method="POST" action="{{ route('privacy-registri.tipici') }}" class="mb-3">@csrf<button type="submit" class="btn btn-outline-primary">Aggiungi le voci tipiche</button></form>
        <details><summary>Nuovo trattamento</summary>
    <form method="POST" action="{{ route('privacy-registri.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Trattamento *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome') }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="base_giuridica">Base giuridica *</label><input type="text" class="form-control" id="base_giuridica" name="base_giuridica" value="{{ old('base_giuridica') }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="finalita">Finalità *</label><textarea class="form-control" id="finalita" name="finalita" rows="3" required>{{ old('finalita') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="dati">Categorie di dati *</label><textarea class="form-control" id="dati" name="dati" rows="3" required>{{ old('dati') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="interessati">Interessati *</label><input type="text" class="form-control" id="interessati" name="interessati" value="{{ old('interessati') }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="conservazione">Conservazione *</label><input type="text" class="form-control" id="conservazione" name="conservazione" value="{{ old('conservazione') }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="destinatari">Destinatari</label><textarea class="form-control" id="destinatari" name="destinatari" rows="3">{{ old('destinatari') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="misure">Misure di sicurezza</label><textarea class="form-control" id="misure" name="misure" rows="3">{{ old('misure') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="trasferimenti">Trasferimenti fuori dallo SEE</label><input type="text" class="form-control" id="trasferimenti" name="trasferimenti" value="{{ old('trasferimenti') }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="rivisto_il">Rivisto il</label><input type="date" class="form-control" id="rivisto_il" name="rivisto_il" value="{{ old('rivisto_il') }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
        </details>
    @endcan
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Violazioni dei dati</h2>
    <p class="text-muted">Si registrano tutte, anche quelle senza notifica (art. 33 GDPR). La notifica al Garante va fatta entro 72 ore dalla scoperta.</p>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Scoperta</th><th>Che cosa è successo</th><th>Notifica</th><th></th></tr></thead>
    <tbody>
        @forelse ($violazioni as $v)
            @php($entro = $v->notificareEntro())
            <tr><td>{{ $v->scoperta_il->format('d/m/Y H:i') }}</td><td>{{ \Illuminate\Support\Str::limit($v->descrizione, 120) }}</td>
                <td>@if ($v->notificata_il)Fatta il {{ $v->notificata_il->format('d/m/Y H:i') }}@elseif ($entro)<span class="text-danger">Entro il {{ $entro->format('d/m/Y H:i') }}</span>@else Non dovuta @endif
                    @if ($v->rischio === 'elevato' && ! $v->interessati_avvisati_il)<div class="small text-danger">Avvisa le persone coinvolte.</div>@endif</td>
                <td class="text-end text-nowrap">@can('update', $v)<a href="{{ route('privacy-registri.violazioni.edit', $v) }}" class="btn btn-sm btn-outline-secondary">Modifica</a>@endcan <a href="{{ route('allegati.index', ['violazioni', $v]) }}" class="btn btn-sm btn-outline-secondary">Allegati ({{ $v->media_count }})</a></td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna violazione.</td></tr>
        @endforelse
    </tbody>
</table></div>
    @can('create', \App\Models\ViolazioneDati::class)
        <details><summary>Registra una violazione</summary>
    <form method="POST" action="{{ route('privacy-registri.violazioni.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="v-scoperta_il">Scoperta il *</label><input type="datetime-local" class="form-control" id="v-scoperta_il" name="scoperta_il" value="{{ old('scoperta_il', '') }}" required></div>
            <div class="col-md-6"><label class="form-label" for="v-dati_coinvolti">Dati coinvolti *</label><input type="text" class="form-control" id="v-dati_coinvolti" name="dati_coinvolti" value="{{ old('dati_coinvolti') }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="v-descrizione">Che cosa è successo *</label><textarea class="form-control" id="v-descrizione" name="descrizione" rows="3" required>{{ old('descrizione') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-conseguenze">Conseguenze probabili</label><textarea class="form-control" id="v-conseguenze" name="conseguenze" rows="3">{{ old('conseguenze') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-misure">Misure prese</label><textarea class="form-control" id="v-misure" name="misure" rows="3">{{ old('misure') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-motivazione_rischio">Valutazione del rischio</label><textarea class="form-control" id="v-motivazione_rischio" name="motivazione_rischio" rows="3">{{ old('motivazione_rischio') }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="v-rischio">Rischio per le persone</label><select class="form-select" id="v-rischio" name="rischio">@foreach (\App\Models\ViolazioneDati::RISCHI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('rischio', 'probabile') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-6"><label class="form-label" for="v-interessati_numero">Persone coinvolte</label><input type="number" class="form-control" id="v-interessati_numero" name="interessati_numero" value="{{ old('interessati_numero') }}" min="0"></div>
            <div class="col-md-6"><label class="form-label" for="v-notificata_il">Notificata al Garante il</label><input type="datetime-local" class="form-control" id="v-notificata_il" name="notificata_il" value="{{ old('notificata_il', '') }}"></div>
            <div class="col-md-6"><label class="form-label" for="v-interessati_avvisati_il">Interessati avvisati il</label><input type="date" class="form-control" id="v-interessati_avvisati_il" name="interessati_avvisati_il" value="{{ old('interessati_avvisati_il') }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Registra</button></div>
        </div>
    </form>
        </details>
    @endcan
</div></div>
@endsection
