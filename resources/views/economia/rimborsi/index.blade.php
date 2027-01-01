@extends('layouts.app')

@section('title', 'Rimborsi spese')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0"><i class="bi bi-receipt-cutoff me-2"></i>Rimborsi ai volontari</h1>
    @can('create', \App\Models\RimborsoSpese::class)<a href="{{ route('rimborsi.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo rimborso</a>@endcan
    <p class="text-muted mb-0 w-100">I volontari li chiedono dall'area soci; chi consegna il modulo su carta si registra da qui. Prima di accettare autocertificazioni serve una delibera sulle spese ammesse.</p>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="{{ route('rimborsi.index') }}" class="btn btn-sm {{ $filtro ? 'btn-outline-secondary' : 'btn-secondary' }}">Tutti</a>
    @foreach (\App\Models\RimborsoSpese::STATI as $stato => $nome)
        <a href="{{ route('rimborsi.index', ['stato' => $stato]) }}" class="btn btn-sm {{ $filtro === $stato ? 'btn-secondary' : 'btn-outline-secondary' }}">{{ $nome }} ({{ $conteggi[$stato] ?? 0 }})</a>
    @endforeach
</div>
<div class="table-responsive"><table class="table table-hover align-middle">
    <thead><tr><th>Data</th><th>Volontario</th><th>Attività</th><th class="text-end">Totale</th><th>Stato</th></tr></thead>
    <tbody>
        @forelse ($rimborsi as $rimborso)
            <tr><td>{{ \App\Support\OraItaliana::di($rimborso->created_at)?->format('d/m/Y') }}</td><td>{{ $rimborso->socio?->nome_completo }}</td><td><a href="{{ route('rimborsi.show', $rimborso) }}">{{ $rimborso->descrizione }}</a></td><td class="text-end text-nowrap">€ {{ number_format((float) $rimborso->totale, 2, ',', '.') }}</td><td>{{ \App\Models\RimborsoSpese::STATI[$rimborso->stato] }}</td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessuna richiesta.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $rimborsi->links() }}
@can('create', \App\Models\RimborsoSpese::class)
    <details class="card mt-4" @if ($errors->hasAny(['delibera_km', 'tariffa_km'])) open @endif>
        <summary class="card-header">Rimborso dei chilometri: {{ $chilometri->chilometriAttivi() ? 'attivo, '.number_format($chilometri->tariffa_km, 4, ',', '').' € al km' : 'spento' }}</summary>
        <form method="POST" action="{{ route('rimborsi.chilometri') }}" class="card-body">
            @csrf @method('PUT')
            <p class="text-muted">La legge ammette solo spese sostenute davvero e documentate, e vieta i rimborsi forfettari (art. 17 D.Lgs. 117/2017). Servono una delibera con criteri e tariffa, per esempio dalle tabelle ACI, e un documento per ogni viaggio. Verificate la delibera con il vostro consulente.</p>
            <div class="row g-3">
                <div class="col-md-8"><label class="form-label" for="delibera_km">Estremi della delibera</label><input type="text" class="form-control @error('delibera_km') is-invalid @enderror" id="delibera_km" name="delibera_km" maxlength="200" value="{{ old('delibera_km', $chilometri->delibera_km) }}" placeholder="Consiglio direttivo del 10/01/2027, n. 2">@error('delibera_km')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <div class="col-md-4"><label class="form-label" for="tariffa_km">Euro al chilometro</label><input type="number" step="0.0001" min="0.0001" max="{{ \App\Settings\RimborsiVolontariSettings::TARIFFA_MASSIMA }}" inputmode="decimal" class="form-control @error('tariffa_km') is-invalid @enderror" id="tariffa_km" name="tariffa_km" value="{{ old('tariffa_km', $chilometri->tariffa_km) }}">@error('tariffa_km')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            </div>
            <p class="form-text">Per spegnerli svuota tutti e due i campi. Le richieste già fatte tengono la loro tariffa.</p>
            <button type="submit" class="btn btn-outline-primary">Salva</button>
        </form>
    </details>
@endcan
@endsection
