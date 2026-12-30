@extends('layouts.app')

@section('title', $pratica->nome())

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $pratica->nome() }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('pratiche.index') }}" class="btn btn-outline-secondary">Tutte le pratiche</a></div>
</div>
<p>{{ $tipo['evento'] }}: {{ $pratica->evento_il->format('d/m/Y') }}.
    @if ($pratica->entro()) Da inviare entro il <strong>{{ $pratica->entro()->format('d/m/Y') }}</strong>.@endif
    @if ($pratica->tipo === 'sport') Per i dati e le attività sportive senti l'ente di affiliazione: di solito li invia lui e può chiederli prima.@endif</p>
<div class="row g-4">
    <div class="col-lg-6">
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati da riportare</h2>
    <dl class="mb-0">
        @foreach ($dati as $etichetta => $valore)
            <dt class="small text-muted">{{ $etichetta }}</dt><dd>@if ($valore !== ''){{ $valore }}@else<span class="text-danger">Manca</span>@endif</dd>
        @endforeach
    </dl>
    @if (str_starts_with($tipo['registro'], 'RUNTS'))<p class="small text-muted mb-0">Il portale chiede anche la PEC dell'associazione e un recapito telefonico.</p>@endif
</div></div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-4"><form method="POST" action="{{ route('pratiche.update', $pratica) }}" class="card-body">
            @csrf
            @method('PUT')
            <h2 class="h5">Avanzamento</h2>
            @foreach ($tipo['documenti'] as $i => $documento)
                <div class="form-check"><input type="checkbox" class="form-check-input" id="d{{ $i }}" name="documenti[]" value="{{ $i }}" @checked(in_array($i, $pratica->documenti ?? [], true))><label class="form-check-label" for="d{{ $i }}">{{ $documento }}</label></div>
            @endforeach
            <div class="row g-2 mt-2">
            <div class="col-6"><label class="form-label" for="inviata_il">Inviata il</label><input type="date" class="form-control" id="inviata_il" name="inviata_il" value="{{ old('inviata_il', $pratica?->inviata_il?->toDateString()) }}"></div>
            <div class="col-6"><label class="form-label" for="conclusa_il">Accolta il</label><input type="date" class="form-control" id="conclusa_il" name="conclusa_il" value="{{ old('conclusa_il', $pratica?->conclusa_il?->toDateString()) }}"></div>
            <div class="col-12"><label class="form-label" for="numero_pratica">Numero della pratica</label><input type="text" class="form-control" id="numero_pratica" name="numero_pratica" value="{{ old('numero_pratica', $pratica?->numero_pratica) }}" maxlength="60"></div>
            <div class="col-12"><label class="form-label" for="note">Note</label><textarea class="form-control" id="note" name="note" rows="3" maxlength="5000">{{ old('note', $pratica?->note) }}</textarea></div>
            </div>
            @can('update', $pratica)<button type="submit" class="btn btn-primary mt-2">Salva</button>@endcan
        </form></div>
    </div>
</div>
@if ($pratica->tipo === 'sport')
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Attività didattica e formativa del {{ $pratica->evento_il->year }}</h2>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Attività</th><th>Disciplina</th><th>Periodo</th><th class="text-end">Iscritti</th></tr></thead>
    <tbody>
        @forelse ($attivita as $riga)
            <tr><td>{{ $riga['nome'] }}<div class="small text-muted">{{ $riga['tipo'] }}</div></td><td>{{ $riga['disciplina'] }}</td><td>{{ $riga['dal'] }} – {{ $riga['al'] }}</td><td class="text-end">{{ $riga['partecipanti'] }}</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessun corso in questo anno.</td></tr>
        @endforelse
    </tbody>
</table></div>
    <a href="{{ route('pratiche.export', $pratica) }}" class="btn btn-sm btn-outline-secondary">Scarica CSV</a>
</div></div>
@endif
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Tutto in un file</h2>
    <p class="small text-muted">{{ $pratica->tipo === 'bilancio'
        ? 'Rendiconto per cassa, verbale di approvazione, raccolte fondi e bilancio sociale dell\'esercizio, in PDF/A, con gli allegati e i dati da riportare.'
        : 'Gli allegati della pratica e i dati da riportare.' }} Un LEGGIMI dice che cosa manca. Niente parte da solo: l'invio si fa sul portale.</p>
    <form method="GET" action="{{ route('pratiche.fascicolo', $pratica) }}" class="row g-2 align-items-end">
        @if ($pratica->tipo === 'bilancio')
            <div class="col-auto"><label class="form-label" for="modello">Modello del rendiconto</label><select class="form-select" id="modello" name="modello"><option value="D">D, per cassa</option><option value="E">E, in forma aggregata</option></select></div>
        @endif
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary"><i class="bi bi-file-earmark-zip me-1"></i>Scarica lo ZIP</button></div>
    </form>
</div></div>
@include('allegati._elenco', ['tipo' => 'pratiche', 'modello' => $pratica])
<div class="d-flex gap-2 mt-2">
    @can('update', $pratica)<a href="{{ route('allegati.index', ['pratiche', $pratica]) }}" class="btn btn-sm btn-outline-secondary">Aggiungi documenti</a>@endcan
    @can('delete', $pratica)<form method="POST" action="{{ route('pratiche.destroy', $pratica) }}" class="d-inline" data-conferma="Eliminare la pratica?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
</div>
@endsection
