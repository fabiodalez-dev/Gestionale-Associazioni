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
            <tr><td>{{ $rimborso->created_at?->format('d/m/Y') }}</td><td>{{ $rimborso->socio?->nome_completo }}</td><td><a href="{{ route('rimborsi.show', $rimborso) }}">{{ $rimborso->descrizione }}</a></td><td class="text-end text-nowrap">€ {{ number_format((float) $rimborso->totale, 2, ',', '.') }}</td><td>{{ \App\Models\RimborsoSpese::STATI[$rimborso->stato] }}</td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessuna richiesta.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $rimborsi->links() }}
@endsection
