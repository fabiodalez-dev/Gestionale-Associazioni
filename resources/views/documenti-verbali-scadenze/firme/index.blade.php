@extends('layouts.app')

@section('title', 'Documenti da firmare')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Documenti da firmare</h1></div>

</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Documento</th><th>Entro il</th><th class="text-end">Firme</th></tr></thead>
    <tbody>
        @forelse ($richieste as $r)
            <tr><td><a href="{{ route('firme.show', $r) }}">{{ $r->titolo }}</a></td><td>{{ $r->scade_il->format('d/m/Y') }}</td><td class="text-end">{{ $r->firmate_count }} su {{ $r->firme_count }}</td></tr>
        @empty
            <tr><td colspan="3" class="text-center text-muted py-4">Nessun documento.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $richieste->links() }}
@can('create', \App\Models\RichiestaFirma::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Manda un documento da firmare</h2>
    <form method="POST" enctype="multipart/form-data" action="{{ route('firme.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="titolo">Titolo *</label><input type="text" class="form-control" id="titolo" name="titolo" value="{{ old('titolo') }}" required maxlength="200"></div>
            <div class="col-md-3"><label class="form-label" for="file">PDF *</label><input type="file" class="form-control" id="file" name="file" accept=".pdf" required></div>
            <div class="col-md-3"><label class="form-label" for="scade_il">Da firmare entro *</label><input type="date" class="form-control" id="scade_il" name="scade_il" value="{{ old('scade_il', \App\Support\OraItaliana::giorno()->addDays(30)->toDateString()) }}" required></div>
            <div class="col-12"><label class="form-label" for="testo">Messaggio</label><textarea class="form-control" id="testo" name="testo" rows="3" maxlength="5000">{{ old('testo') }}</textarea></div>
            @include('soci._destinatari')
            <div class="col-12"><button type="submit" class="btn btn-primary">Invia</button></div>
        </div>
    </form>
</div></div>
@endcan
<p class="small text-muted">È una firma elettronica semplice: identifica chi ha ricevuto il codice, e il suo valore lo decide il giudice caso per caso. Per gli atti che la legge vuole con firma avanzata o qualificata non basta.</p>
@endsection
