@extends('layouts.app')

@section('title', 'Convenzioni')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Convenzioni</h1><p class="text-muted mb-0">I soci le trovano nell'area riservata. Chi fa lo sconto inquadra il QR della tessera e vede se è valida.</p></div>

</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Convenzione</th><th>Vantaggio</th><th>Periodo</th><th></th></tr></thead>
    <tbody>
        @forelse ($convenzioni as $c)
            <tr><td>{{ $c->nome }}@if ($c->sul_sito)<div class="small text-muted">Sul sito</div>@endif</td><td>{{ $c->vantaggio }}</td><td @class(['text-danger' => $c->al?->lt(\App\Support\OraItaliana::giorno())])>{{ $c->dal?->format('d/m/Y') }}{{ $c->al ? ' – '.$c->al->format('d/m/Y') : '' }}</td><td class="text-end text-nowrap">@can('update', $c)<a href="{{ route('convenzioni.edit', $c) }}" class="btn btn-sm btn-outline-secondary">Modifica</a>@endcan @can('delete', $c)<form method="POST" action="{{ route('convenzioni.destroy', $c) }}" class="d-inline" data-conferma="Eliminare la convenzione?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna convenzione.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $convenzioni->links() }}
@can('create', \App\Models\Convenzione::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuova convenzione</h2>
    <form method="POST" action="{{ route('convenzioni.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Chi la offre *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome') }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="vantaggio">Vantaggio *</label><input type="text" class="form-control" id="vantaggio" name="vantaggio" value="{{ old('vantaggio') }}" required maxlength="255" placeholder="Es. 10% di sconto"></div>
            <div class="col-md-6"><label class="form-label" for="indirizzo">Indirizzo</label><input type="text" class="form-control" id="indirizzo" name="indirizzo" value="{{ old('indirizzo') }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="contatto">Contatto</label><input type="text" class="form-control" id="contatto" name="contatto" value="{{ old('contatto') }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="sito">Sito</label><input type="url" class="form-control" id="sito" name="sito" value="{{ old('sito') }}" maxlength="500"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal</label><input type="date" class="form-control" id="dal" name="dal" value="{{ old('dal') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="al">Al</label><input type="date" class="form-control" id="al" name="al" value="{{ old('al') }}"></div>
            <div class="col-12"><label class="form-label" for="descrizione">Condizioni</label><textarea class="form-control" id="descrizione" name="descrizione" rows="3" maxlength="5000">{{ old('descrizione') }}</textarea></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="sul_sito" name="sul_sito" value="1" @checked(old('sul_sito', false))><label class="form-check-label" for="sul_sito">Mostra anche sul sito pubblico</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
</div></div>
@endcan
@endsection
