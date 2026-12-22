@extends('layouts.app')

@section('title', 'Safeguarding')

@php
    // I due moduli hanno gli stessi campi: dopo un errore ognuno riprende solo i suoi
    $nomina = old('modulo') === 'nomina';
    $vecchio = fn (string $campo, $altrimenti = null) => $nomina ? $altrimenti : old($campo, $altrimenti);
    $nuovo = fn (string $campo) => $nomina ? old($campo) : null;
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Safeguarding</h1><p class="text-muted mb-0">Contro abusi, violenze e discriminazioni nello sport (D.Lgs. 39/2021, art. 16).</p></div>
    <div class="d-flex flex-wrap gap-2">@can('viewAny', \App\Models\SegnalazioneSafeguarding::class)<a href="{{ route('safeguarding.segnalazioni') }}" class="btn btn-primary">Segnalazioni</a>@endcan</div>
</div>
@if ($mancanze !== [])
    <div class="alert alert-warning"><ul class="mb-0">@foreach ($mancanze as $mancanza)<li>{{ $mancanza }}</li>@endforeach</ul></div>
@endif
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Responsabile</h2>
    @if ($responsabile)
        <p>In carica: <strong>{{ $responsabile->nome }}</strong>, dal {{ $responsabile->nominato_il->format('d/m/Y') }}.
            @if ($associazione->isVisibilePubblicamente())<a href="{{ route('pubblico.safeguarding.show', $associazione->slug) }}">Pagina sul sito</a>@endif</p>
        @can('update', $responsabile)
    <form method="POST" action="{{ route('safeguarding.responsabile.update', $responsabile) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            @if (! $responsabile->utente_id && ! $responsabile->segnalazioni()->exists())
            <div class="col-md-6"><label class="form-label" for="r-utente_id">Utente del gestionale</label><select class="form-select" id="r-utente_id" name="utente_id"><option value="">Nessuno</option>@foreach ($utenti as $utente)<option value="{{ $utente->id }}" @selected($responsabile->utente_id === $utente->id)>{{ $utente->nome_completo }}</option>@endforeach</select><div class="form-text">Solo questo utente leggerà le segnalazioni.</div></div>
            @endif
            <div class="col-md-6"><label class="form-label" for="r-nome">Nome e cognome *</label><input type="text" class="form-control" id="r-nome" name="nome" value="{{ $vecchio('nome', $responsabile?->nome) }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="r-email">Email *</label><input type="email" class="form-control" id="r-email" name="email" value="{{ $vecchio('email', $responsabile?->email) }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="r-telefono">Telefono</label><input type="text" class="form-control" id="r-telefono" name="telefono" value="{{ $vecchio('telefono', $responsabile?->telefono) }}" maxlength="30"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="r-nominato_il">Nominato il *</label><input type="date" class="form-control" id="r-nominato_il" name="nominato_il" value="{{ $vecchio('nominato_il', $responsabile?->nominato_il?->toDateString()) }}" required></div>
            <div class="col-6 col-md-3"><label class="form-label" for="r-casellario_il">Certificato del casellario</label><input type="date" class="form-control" id="r-casellario_il" name="casellario_il" value="{{ $vecchio('casellario_il', $responsabile?->casellario_il?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="r-comunicato_il">Comunicato all'ente</label><input type="date" class="form-control" id="r-comunicato_il" name="comunicato_il" value="{{ $vecchio('comunicato_il', $responsabile?->comunicato_il?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="r-cessato_il">Fine incarico</label><input type="date" class="form-control" id="r-cessato_il" name="cessato_il" value="{{ $vecchio('cessato_il', $responsabile?->cessato_il?->toDateString()) }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
        <a href="{{ route('allegati.index', ['responsabile-safeguarding', $responsabile]) }}" class="btn btn-sm btn-outline-secondary mt-2">Documenti della nomina</a>
        @endcan
    @endif
    @can('create', \App\Models\ResponsabileSafeguarding::class)
        <details class="mt-3" @if (! $responsabile || $nomina) open @endif><summary>Nomina un responsabile</summary>
    <form method="POST" action="{{ route('safeguarding.responsabile.store') }}">
        @csrf
        <input type="hidden" name="modulo" value="nomina">
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="n-utente_id">Utente del gestionale</label><select class="form-select" id="n-utente_id" name="utente_id"><option value="">Nessuno</option>@foreach ($utenti as $utente)<option value="{{ $utente->id }}" @selected($nuovo('utente_id') === $utente->id)>{{ $utente->nome_completo }}</option>@endforeach</select><div class="form-text">Solo questo utente leggerà le segnalazioni.</div></div>
            <div class="col-md-6"><label class="form-label" for="n-nome">Nome e cognome *</label><input type="text" class="form-control" id="n-nome" name="nome" value="{{ $nuovo('nome') }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="n-email">Email *</label><input type="email" class="form-control" id="n-email" name="email" value="{{ $nuovo('email') }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="n-telefono">Telefono</label><input type="text" class="form-control" id="n-telefono" name="telefono" value="{{ $nuovo('telefono') }}" maxlength="30"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="n-nominato_il">Nominato il *</label><input type="date" class="form-control" id="n-nominato_il" name="nominato_il" value="{{ $nuovo('nominato_il') }}" required></div>
            <div class="col-6 col-md-3"><label class="form-label" for="n-casellario_il">Certificato del casellario</label><input type="date" class="form-control" id="n-casellario_il" name="casellario_il" value="{{ $nuovo('casellario_il') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="n-comunicato_il">Comunicato all'ente</label><input type="date" class="form-control" id="n-comunicato_il" name="comunicato_il" value="{{ $nuovo('comunicato_il') }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Registra la nomina</button></div>
        </div>
    </form>
        </details>
    @endcan
    @if ($responsabili->count() > 1)<p class="small text-muted mt-3 mb-0">Precedenti: @foreach ($responsabili->whereNotNull('cessato_il') as $r){{ $r->nome }} ({{ $r->nominato_il->format('d/m/Y') }} – {{ $r->cessato_il->format('d/m/Y') }}){{ $loop->last ? '.' : ', ' }}@endforeach</p>@endif
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Documenti</h2>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Documento</th><th>Adottato il</th><th>Da rivedere entro</th><th></th></tr></thead>
    <tbody>
        @forelse ($documenti as $documento)
            <tr><td>{{ \App\Models\DocumentoSafeguarding::TIPI[$documento->tipo] ?? '' }}<div class="small text-muted">{{ $documento->pubblicato_il ? 'Sul sito dal '.$documento->pubblicato_il->format('d/m/Y') : 'Non pubblicato' }}</div></td><td>{{ $documento->adottato_il->format('d/m/Y') }}</td><td>{{ $documento->rivedere_entro?->format('d/m/Y') }}</td>
                <td class="text-end"><a href="{{ route('allegati.index', ['safeguarding', $documento]) }}" class="btn btn-sm btn-outline-secondary">File ({{ $documento->media_count }})</a>
                    @can('update', $documento)<form method="POST" action="{{ route('safeguarding.documenti.pubblica', $documento) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">{{ $documento->pubblicato_il ? 'Togli dal sito' : 'Pubblica' }}</button></form>
                    <form method="POST" action="{{ route('safeguarding.documenti.destroy', $documento) }}" class="d-inline" data-conferma="Eliminare il documento e i suoi file?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessun documento.</td></tr>
        @endforelse
    </tbody>
</table></div>
    @can('create', \App\Models\DocumentoSafeguarding::class)
    <form method="POST" action="{{ route('safeguarding.documenti.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="tipo">Documento</label><select class="form-select" id="tipo" name="tipo">@foreach (\App\Models\DocumentoSafeguarding::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('tipo', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="adottato_il">Adottato il *</label><input type="date" class="form-control" id="adottato_il" name="adottato_il" value="{{ old('adottato_il') }}" required></div>
            <div class="col-6 col-md-3"><label class="form-label" for="pubblicato_il">Sul sito dal</label><input type="date" class="form-control" id="pubblicato_il" name="pubblicato_il" value="{{ old('pubblicato_il') }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
    @endcan
</div></div>
@endsection
