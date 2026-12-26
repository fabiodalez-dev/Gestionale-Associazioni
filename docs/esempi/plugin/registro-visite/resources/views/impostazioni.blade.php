@extends('layouts.app')

@section('title', 'Registro delle visite')

@section('content')
<h1 class="h2 pt-3 pb-2 mb-3 border-bottom">Registro delle visite</h1>
<form method="POST" action="{{ route('plugin.registro-visite.salva') }}" class="card card-body">
    @csrf
    <label class="form-label" for="nota">Nota da scrivere quando non se ne mette una</label>
    <input type="text" class="form-control mb-2" id="nota" name="nota" maxlength="200" value="{{ old('nota', $impostazione->nota) }}">
    <label class="form-label" for="mesi">Dopo quanti mesi cancellare le visite</label>
    <input type="number" class="form-control" id="mesi" name="mesi" min="1" max="120" value="{{ old('mesi', $impostazione->mesi) }}" aria-describedby="mesi-aiuto">
    <div class="form-text mb-2" id="mesi-aiuto">Lascia vuoto per tenerle sempre.</div>
    <div><button type="submit" class="btn btn-primary">Salva</button></div>
</form>
@endsection
