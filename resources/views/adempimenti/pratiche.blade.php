@extends('layouts.app')

@section('title', 'Pratiche dei registri')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Pratiche dei registri</h1><p class="text-muted mb-0">Documenti e termini per il RUNTS e per il Registro dello sport. L'invio si fa sui portali.</p></div>

</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Pratica</th><th>Data</th><th>Entro</th><th>Stato</th></tr></thead>
    <tbody>
        @forelse ($pratiche as $pratica)
            @php($entro = $pratica->entro())
            <tr><td><a href="{{ route('pratiche.show', $pratica) }}">{{ $pratica->nome() }}</a></td><td>{{ $pratica->evento_il->format('d/m/Y') }}</td><td @class(['text-danger' => ! $pratica->inviata_il && $entro?->lt(\App\Support\OraItaliana::giorno())])>{{ $entro?->format('d/m/Y') ?? 'Nessun termine' }}</td>
                <td>{{ $pratica->conclusa_il ? 'Conclusa' : ($pratica->inviata_il ? 'Inviata il '.$pratica->inviata_il->format('d/m/Y') : 'Da inviare') }}</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna pratica.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $pratiche->links() }}
@can('create', \App\Models\PraticaRegistro::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuova pratica</h2>
    <form method="POST" action="{{ route('pratiche.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="tipo">Pratica</label><select class="form-select" id="tipo" name="tipo">@foreach (collect($tipi)->map(fn (array $t) => $t['registro'].': '.$t['nome']) as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('tipo', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-6"><label class="form-label" for="evento_il">Data da cui parte il termine *</label><input type="date" class="form-control" id="evento_il" name="evento_il" value="{{ old('evento_il') }}" required><div class="form-text">Assemblea, nomina, variazione o chiusura dell'esercizio. Per gli aggiornamenti annuali, il 31 dicembre dell'anno.</div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Apri pratica</button></div>
        </div>
    </form>
</div></div>
@endcan
@endsection
