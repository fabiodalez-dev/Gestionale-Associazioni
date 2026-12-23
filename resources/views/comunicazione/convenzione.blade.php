@extends('layouts.app')

@section('title', $convenzione->nome)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $convenzione->nome }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('convenzioni.index') }}" class="btn btn-outline-secondary">Tutte le convenzioni</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati</h2>
    <form method="POST" action="{{ route('convenzioni.update', $convenzione) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Chi la offre *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $convenzione?->nome) }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="vantaggio">Vantaggio *</label><input type="text" class="form-control" id="vantaggio" name="vantaggio" value="{{ old('vantaggio', $convenzione?->vantaggio) }}" required maxlength="255" placeholder="Es. 10% di sconto"></div>
            <div class="col-md-6"><label class="form-label" for="indirizzo">Indirizzo</label><input type="text" class="form-control" id="indirizzo" name="indirizzo" value="{{ old('indirizzo', $convenzione?->indirizzo) }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="contatto">Contatto</label><input type="text" class="form-control" id="contatto" name="contatto" value="{{ old('contatto', $convenzione?->contatto) }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="sito">Sito</label><input type="url" class="form-control" id="sito" name="sito" value="{{ old('sito', $convenzione?->sito) }}" maxlength="500"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal</label><input type="date" class="form-control" id="dal" name="dal" value="{{ old('dal', $convenzione?->dal?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="al">Al</label><input type="date" class="form-control" id="al" name="al" value="{{ old('al', $convenzione?->al?->toDateString()) }}"></div>
            <div class="col-12"><label class="form-label" for="descrizione">Condizioni</label><textarea class="form-control" id="descrizione" name="descrizione" rows="3" maxlength="5000">{{ old('descrizione', $convenzione?->descrizione) }}</textarea></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="sul_sito" name="sul_sito" value="1" @checked(old('sul_sito', $convenzione?->sul_sito))><label class="form-check-label" for="sul_sito">Mostra anche sul sito pubblico</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
@endsection
