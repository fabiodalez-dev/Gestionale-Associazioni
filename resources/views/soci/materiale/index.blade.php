@extends('layouts.app')

@section('title', 'Divise e materiale')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Divise e materiale</h1><p class="text-muted mb-0">Chi ha ricevuto che cosa, in che taglia, e quanti pezzi mancano.</p></div>
    
</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Articolo</th><th class="text-end">Da consegnare</th><th class="text-end">Consegnati</th><th class="text-end">Da ordinare</th></tr></thead>
    <tbody>
        @forelse ($articoli as $articolo)
            @php($righe = $articolo->riepilogo())
            <tr @class(['text-muted' => $articolo->archiviato])><td><a href="{{ route('materiale.show', $articolo) }}">{{ $articolo->nome }}</a>{{ $articolo->archiviato ? ' (archiviato)' : '' }}</td><td class="text-end">{{ array_sum(array_column($righe, 'prenotati')) }}</td><td class="text-end">{{ array_sum(array_column($righe, 'fuori')) }}</td><td class="text-end">{{ array_sum(array_column($righe, 'da_ordinare')) }}</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessun articolo.</td></tr>
        @endforelse
    </tbody>
</table></div>
@can('create', \App\Models\ArticoloMateriale::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuovo articolo</h2>
    <form method="POST" action="{{ route('materiale.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Nome *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome') }}" required maxlength="150" placeholder="Es. Maglia da gara"></div>
            <div class="col-md-6"><label class="form-label" for="taglie">Taglie e pezzi acquistati</label><input type="text" class="form-control" id="taglie" name="taglie" value="{{ old('taglie', $testoTaglie ?? '') }}" maxlength="1000" placeholder="S 10, M 20, L 15"><div class="form-text">Senza taglie scrivi solo il numero dei pezzi.</div></div>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="da_restituire" name="da_restituire" value="1" @checked(old('da_restituire', false))><label class="form-check-label" for="da_restituire">Va restituito</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
</div></div>
@endcan
@endsection
