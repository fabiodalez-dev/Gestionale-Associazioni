@extends('layouts.app')

@section('title', 'Registro dei volontari')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Registro dei volontari</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('registro-volontari.export') }}" class="btn btn-outline-secondary">CSV per l'assicurazione</a><a href="{{ route('registro-volontari.pdf') }}" class="btn btn-primary">PDF</a></div>
</div>
@if ($scoperte !== [])
    <div class="alert alert-danger">Le polizze valide oggi non bastano per: {{ implode(', ', $scoperte) }}. L'assicurazione è obbligatoria (art. 18 D.Lgs. 117/2017).</div>
@endif
@if ($daVerificare->isNotEmpty())
    <div class="alert alert-warning"><strong>Da verificare: non sono più soci ma nel registro risultano in attività.</strong> Chi esce può restare volontario. Se ha smesso, scrivi la fine dell'attività e avvisa la compagnia.
        <ul class="mb-0">@foreach ($daVerificare as $riga)<li>@can('update', $riga)<a href="{{ route('registro-volontari.edit', $riga) }}" class="alert-link">{{ $riga->nome_completo }}</a>@else{{ $riga->nome_completo }}@endcan, n. {{ $riga->numero }}</li>@endforeach</ul></div>
@endif
@if ($daIscrivere->isNotEmpty())
    <details class="alert alert-info"><summary>{{ $daIscrivere->count() === 1 ? 'Un socio volontario non è' : $daIscrivere->count().' soci volontari non sono' }} nel registro</summary>
        <ul class="list-unstyled mb-0 mt-2">@foreach ($daIscrivere as ['socio' => $socio, 'riga' => $riga])
            <li class="d-flex flex-wrap gap-2 align-items-center mb-1">{{ $socio->cognome }} {{ $socio->nome }} (n. {{ $socio->numero_socio }})
                @if ($riga)
                    <span>nel registro c'è il n. {{ $riga->numero }} con il suo codice fiscale</span>
                    @can('update', $riga)<a href="{{ route('registro-volontari.edit', [$riga, 'numero_socio' => $socio->numero_socio]) }}" class="btn btn-sm btn-outline-primary">Collega</a>@endcan
                @else
                    @can('create', \App\Models\VolontarioRegistro::class)<a href="{{ route('registro-volontari.index', ['numero_socio' => $socio->numero_socio]) }}#iscrivi" class="btn btn-sm btn-outline-primary">Precompila</a>@endcan
                @endif</li>
        @endforeach</ul></details>
@endif
<p>In attività: {{ $attivi['stabile'] ?? 0 }} non occasionali, {{ $attivi['occasionale'] ?? 0 }} occasionali.
    <a href="{{ route('registro-volontari.index', $tutti ? [] : ['stato' => 'tutti']) }}">{{ $tutti ? 'Mostra solo chi è in attività' : 'Mostra anche chi ha cessato' }}</a></p>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>N.</th><th>Volontario</th><th>Codice fiscale</th><th>Residenza</th><th>Periodo</th><th></th></tr></thead>
    <tbody>
        @forelse ($volontari as $volontario)
            <tr><td>{{ $volontario->numero }}</td><td>{{ $volontario->nome_completo }}<div class="small text-muted">{{ \App\Models\VolontarioRegistro::SEZIONI[$volontario->sezione] ?? '' }}</div></td>
                <td>{{ $volontario->codice_fiscale ?: trim($volontario->nato_a.' '.$volontario->nato_il?->format('d/m/Y')) }}</td><td>{{ $volontario->residenza }}</td>
                <td>dal {{ $volontario->iniziato_il->format('d/m/Y') }}@if ($volontario->cessato_il) al {{ $volontario->cessato_il->format('d/m/Y') }}@endif</td>
                <td class="text-end">@can('update', $volontario)<a href="{{ route('registro-volontari.edit', $volontario) }}" class="btn btn-sm btn-outline-secondary">Modifica</a>@endcan</td></tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Nessun volontario nel registro.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $volontari->links() }}
@include('registro._registri-archiviati')
@can('create', \App\Models\VolontarioRegistro::class)
<div class="card mb-4" id="iscrivi"><div class="card-body">
    <h2 class="h5">Iscrivi un volontario</h2>
    <form method="POST" action="{{ route('registro-volontari.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label" for="numero_socio">N. socio</label><input type="text" class="form-control" id="numero_socio" name="numero_socio" value="{{ old('numero_socio', $numeroSocio) }}" maxlength="50"><div class="form-text">Se è un socio, gli altri dati si prendono dalla scheda.</div></div>
            <div class="col-md-4"><label class="form-label" for="sezione">Sezione</label><select class="form-select" id="sezione" name="sezione">@foreach (\App\Models\VolontarioRegistro::SEZIONI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('sezione', 'stabile') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-4"><label class="form-label" for="cognome">Cognome</label><input type="text" class="form-control" id="cognome" name="cognome" value="{{ old('cognome') }}" maxlength="100"></div>
            <div class="col-md-4"><label class="form-label" for="nome">Nome</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome') }}" maxlength="100"></div>
            <div class="col-md-4"><label class="form-label" for="codice_fiscale">Codice fiscale</label><input type="text" class="form-control" id="codice_fiscale" name="codice_fiscale" value="{{ old('codice_fiscale') }}" maxlength="16"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="nato_a">Nato a</label><input type="text" class="form-control" id="nato_a" name="nato_a" value="{{ old('nato_a') }}" maxlength="150"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="nato_il">Nato il</label><input type="date" class="form-control" id="nato_il" name="nato_il" value="{{ old('nato_il') }}"></div>
            <div class="col-md-12"><label class="form-label" for="residenza">Residenza o domicilio</label><input type="text" class="form-control" id="residenza" name="residenza" value="{{ old('residenza') }}" maxlength="255"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="iniziato_il">Inizio attività *</label><input type="date" class="form-control" id="iniziato_il" name="iniziato_il" value="{{ old('iniziato_il', \App\Support\OraItaliana::oggi()->toDateString()) }}" required></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Iscrivi</button></div>
        </div>
    </form>
</div></div>
@endcan
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Polizze</h2>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Compagnia</th><th>Tipo</th><th>Copre</th><th>Periodo</th><th>Giorni per la denuncia</th><th></th></tr></thead>
    <tbody>
        @forelse ($polizze as $polizza)
            <tr><td>{{ $polizza->compagnia }}<div class="small text-muted">n. {{ $polizza->numero }}</div></td><td>{{ \App\Models\PolizzaVolontari::TIPI[$polizza->tipo] ?? '' }}{{ $polizza->persone ? ', '.$polizza->persone.' persone' : '' }}</td><td>{{ \App\Models\PolizzaVolontari::COPERTURE[$polizza->copertura] ?? '' }}</td>
                <td>{{ $polizza->dal->format('d/m/Y') }} – {{ $polizza->al->format('d/m/Y') }}</td>
                <td>
                    @can('update', $polizza)
                        <form method="POST" action="{{ route('registro-volontari.polizze.update', $polizza) }}" class="d-flex gap-1">
                            @csrf @method('PUT')
                            <input type="number" class="form-control form-control-sm" style="max-width: 5.5rem" name="giorni_denuncia" min="1" max="365" value="{{ $polizza->giorni_denuncia }}" aria-label="Giorni per denunciare un sinistro, polizza {{ $polizza->numero }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Salva</button>
                        </form>
                    @else
                        {{ $polizza->giorni_denuncia ?? '—' }}
                    @endcan
                </td>
                <td class="text-end text-nowrap"><a href="{{ route('allegati.index', ['polizze', $polizza]) }}" class="btn btn-sm btn-outline-secondary">Allegati</a> @can('delete', $polizza)<form method="POST" action="{{ route('registro-volontari.polizze.destroy', $polizza) }}" class="d-inline" data-conferma="Eliminare la polizza?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan</td></tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Nessuna polizza.</td></tr>
        @endforelse
    </tbody>
</table></div>
    @can('create', \App\Models\PolizzaVolontari::class)
    <form method="POST" action="{{ route('registro-volontari.polizze.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label" for="compagnia">Compagnia *</label><input type="text" class="form-control" id="compagnia" name="compagnia" value="{{ old('compagnia') }}" required maxlength="150"></div>
            <div class="col-md-4"><label class="form-label" for="numero">Numero *</label><input type="text" class="form-control" id="numero" name="numero" value="{{ old('numero') }}" required maxlength="60"></div>
            <div class="col-md-4"><label class="form-label" for="tipo">Tipo</label><select class="form-select" id="tipo" name="tipo">@foreach (\App\Models\PolizzaVolontari::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('tipo', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="copertura">Copre</label><select class="form-select" id="copertura" name="copertura">@foreach (\App\Models\PolizzaVolontari::COPERTURE as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('copertura', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="persone">Persone</label><input type="number" class="form-control" id="persone" name="persone" value="{{ old('persone') }}" min="1"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal *</label><input type="date" class="form-control" id="dal" name="dal" value="{{ old('dal') }}" required></div>
            <div class="col-6 col-md-3"><label class="form-label" for="al">Al *</label><input type="date" class="form-control" id="al" name="al" value="{{ old('al') }}" required></div>
            <div class="col-md-3"><label class="form-label" for="giorni_denuncia">Giorni per la denuncia</label><input type="number" class="form-control" id="giorni_denuncia" name="giorni_denuncia" value="{{ old('giorni_denuncia') }}" min="1" max="365" aria-describedby="giorni-aiuto"><div class="form-text" id="giorni-aiuto">Li trovi nelle condizioni: servono al registro degli infortuni.</div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi polizza</button></div>
        </div>
    </form>
    @endcan
</div></div>
<p class="small text-muted">Il registro su carta va numerato e bollato da un notaio o dal segretario comunale prima dell'uso (D.M. 6 ottobre 2021): questo elenco serve per compilarlo e stamparlo, non lo sostituisce. L'assicurazione decorre dalle 24 del giorno di iscrizione.</p>
@endsection
