@extends('layouts.app')

@section('title', 'Protocollo')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Protocollo</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('protocollo.pdf', ['anno' => $anno]) }}" class="btn btn-outline-primary">PDF del {{ $anno }}</a></div>
</div>
@can('create', \App\Models\RegistrazioneProtocollo::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuova registrazione</h2>
    <form method="POST" action="{{ route('protocollo.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-6 col-md-3"><label class="form-label" for="verso">Verso</label><select class="form-select" id="verso" name="verso">@foreach (\App\Models\RegistrazioneProtocollo::VERSI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('verso', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="mezzo">Mezzo</label><select class="form-select" id="mezzo" name="mezzo">@foreach (\App\Models\RegistrazioneProtocollo::MEZZI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('mezzo', '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="data">Data del documento *</label><input type="date" class="form-control" id="data" name="data" value="{{ old('data', today()->toDateString()) }}" required></div>
            <div class="col-md-3"><label class="form-label" for="riferimento">Loro protocollo</label><input type="text" class="form-control" id="riferimento" name="riferimento" value="{{ old('riferimento') }}" maxlength="100"></div>
            <div class="col-md-5"><label class="form-label" for="corrispondente">Mittente o destinatario *</label><input type="text" class="form-control" id="corrispondente" name="corrispondente" value="{{ old('corrispondente') }}" required maxlength="200"></div>
            <div class="col-md-7"><label class="form-label" for="oggetto">Oggetto *</label><input type="text" class="form-control" id="oggetto" name="oggetto" value="{{ old('oggetto') }}" required maxlength="255"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Assegna numero</button></div>
        </div>
    </form>
</div></div>
@endcan
<form method="GET" class="row g-2 mb-3">
    <div class="col-auto"><label class="visually-hidden" for="anno">Anno</label><select class="form-select" id="anno" name="anno" data-invio-automatico>@foreach (range(now()->year, now()->year - 10) as $a)<option value="{{ $a }}" @selected($a === $anno)>{{ $a }}</option>@endforeach</select></div>
    <div class="col-auto"><label class="visually-hidden" for="cerca">Cerca</label><input type="search" class="form-control" id="cerca" name="cerca" value="{{ $cerca }}" placeholder="Oggetto o corrispondente"></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-secondary">Cerca</button></div>
</form>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>N.</th><th>Data</th><th>Verso</th><th>Corrispondente</th><th>Oggetto</th><th></th></tr></thead>
    <tbody>
        @forelse ($registrazioni as $r)
            <tr @class(['text-decoration-line-through text-muted' => $r->annullata_il])><td class="text-nowrap">{{ $r->numero_completo }}</td><td>{{ $r->data->format('d/m/Y') }}</td><td>{{ \App\Models\RegistrazioneProtocollo::VERSI[$r->verso] ?? '' }}, {{ \App\Models\RegistrazioneProtocollo::MEZZI[$r->mezzo] ?? '' }}</td><td>{{ $r->corrispondente }}</td><td>{{ $r->oggetto }}@if ($r->riferimento)<div class="small text-muted">rif. {{ $r->riferimento }}</div>@endif @if ($r->annullata_il)<div class="small">Annullata: {{ $r->motivo_annullo }}</div>@endif</td>
                <td class="text-end"><a href="{{ route('allegati.index', ['protocollo', $r]) }}" class="btn btn-sm btn-outline-secondary mb-1">Documenti ({{ $r->media_count }})</a>
                    @if (! $r->annullata_il)@can('update', $r)<details><summary class="small">Annulla</summary><form method="POST" action="{{ route('protocollo.annulla', $r) }}" class="d-flex gap-1">@csrf<input type="text" name="motivo_annullo" class="form-control form-control-sm" maxlength="255" required placeholder="Motivo" aria-label="Motivo dell'annullamento"><button type="submit" class="btn btn-sm btn-outline-danger">Annulla</button></form></details>@endcan @endif</td></tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Nessuna registrazione.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $registrazioni->links() }}
@endsection
