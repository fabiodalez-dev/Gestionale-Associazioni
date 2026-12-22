@extends('layouts.app')

@section('title', $articolo->nome)

@php
    $testoTaglie = collect($articolo->taglie ?? [])->map(fn (int $pezzi, string|int $taglia) => trim($taglia.' '.$pezzi))->implode(', ');
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $articolo->nome }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('materiale.index') }}" class="btn btn-outline-secondary">Tutti gli articoli</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Pezzi</h2>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Taglia</th><th class="text-end">Acquistati</th><th class="text-end">Fuori</th><th class="text-end">Da consegnare</th><th class="text-end">Da ordinare</th></tr></thead>
    <tbody>
        @forelse ($articolo->riepilogo() as $riga)
            <tr><td>{{ $riga['taglia'] !== '' ? $riga['taglia'] : ($articolo->nomiTaglie() ? 'Da scegliere' : 'Unica') }}</td><td class="text-end">{{ $riga['acquistati'] }}</td><td class="text-end">{{ $riga['fuori'] }}</td><td class="text-end">{{ $riga['prenotati'] }}</td><td class="text-end">{{ $riga['da_ordinare'] }}</td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessun pezzo.</td></tr>
        @endforelse
    </tbody>
</table></div>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Soci</h2>
    @forelse ($consegne as $c)
        <form method="POST" action="{{ route('materiale.consegne.update', [$articolo, $c]) }}" class="row g-2 align-items-end border-bottom pb-2 mb-2">
            @csrf
            @method('PUT')
            <div class="col-md-3">{{ $c->socio?->nome_completo }}@if ($c->quantita > 1), {{ $c->quantita }} pezzi @endif<div class="small text-muted">{{ $c->reso_il ? 'Reso' : ($c->consegnato_il ? 'Consegnato' : 'Da consegnare') }}</div></div>
            @if ($articolo->nomiTaglie())<div class="col-4 col-md-1"><label class="form-label small" for="t{{ $c->id }}">Taglia</label><select class="form-select form-select-sm" id="t{{ $c->id }}" name="taglia"><option value=""></option>@foreach ($articolo->nomiTaglie() as $taglia)<option @selected($c->taglia === $taglia)>{{ $taglia }}</option>@endforeach</select></div>@endif
            <div class="col-8 col-md-2"><label class="form-label small" for="c{{ $c->id }}">Consegnato il</label><input type="date" class="form-control form-control-sm" id="c{{ $c->id }}" name="consegnato_il" value="{{ $c->consegnato_il?->toDateString() }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="r{{ $c->id }}">Reso il</label><input type="date" class="form-control form-control-sm" id="r{{ $c->id }}" name="reso_il" value="{{ $c->reso_il?->toDateString() }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="n{{ $c->id }}">Note</label><input type="text" class="form-control form-control-sm" id="n{{ $c->id }}" name="note" maxlength="255" value="{{ $c->note }}"></div>
            @can('update', $articolo)<div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary">Salva</button>@if (! $c->consegnato_il) <button type="submit" form="togli-{{ $c->id }}" class="btn btn-sm btn-outline-danger">Togli</button>@endif</div>@endcan
        </form>
        @if (! $c->consegnato_il)<form id="togli-{{ $c->id }}" method="POST" action="{{ route('materiale.consegne.destroy', [$articolo, $c]) }}">@csrf @method('DELETE')</form>@endif
    @empty
        <p class="text-muted">Nessun socio.</p>
    @endforelse
    {{ $consegne->links() }}
</div></div>
@can('update', $articolo)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Assegna ai soci</h2>
    <form method="POST" action="{{ route('materiale.assegna', $articolo) }}">
        @csrf
        <div class="row g-2">
            @include('soci._destinatari')
            @if ($articolo->nomiTaglie())<div class="col-6 col-md-3"><label class="form-label" for="taglia">Taglia</label><select class="form-select" id="taglia" name="taglia"><option value="">La sceglie il socio</option>@foreach ($articolo->nomiTaglie() as $taglia)<option>{{ $taglia }}</option>@endforeach</select></div>@endif
            <div class="col-6 col-md-3"><label class="form-label" for="quantita">Pezzi a testa *</label><input type="number" class="form-control" id="quantita" name="quantita" value="{{ old('quantita', 1) }}" required min="1" max="100"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Assegna</button></div>
        </div>
    </form>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Articolo</h2>
    <form method="POST" action="{{ route('materiale.update', $articolo) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Nome *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $articolo?->nome) }}" required maxlength="150" placeholder="Es. Maglia da gara"></div>
            <div class="col-md-6"><label class="form-label" for="taglie">Taglie e pezzi acquistati</label><input type="text" class="form-control" id="taglie" name="taglie" value="{{ old('taglie', $testoTaglie ?? '') }}" maxlength="1000" placeholder="S 10, M 20, L 15"><div class="form-text">Senza taglie scrivi solo il numero dei pezzi.</div></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="da_restituire" name="da_restituire" value="1" @checked(old('da_restituire', $articolo?->da_restituire))><label class="form-check-label" for="da_restituire">Va restituito</label></div></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="archiviato" name="archiviato" value="1" @checked(old('archiviato', $articolo?->archiviato))><label class="form-check-label" for="archiviato">Archiviato</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
    @can('delete', $articolo)<form method="POST" action="{{ route('materiale.destroy', $articolo) }}" class="d-inline" data-conferma="Eliminare questo articolo?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
@endcan
@endsection
