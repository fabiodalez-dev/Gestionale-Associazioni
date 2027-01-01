@extends('layouts.app')

@section('title', 'Storico importazioni - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-clock-history me-2"></i>Storico importazioni</h1>
        <div class="d-flex gap-2">
            <a href="{{ route('soci.import') }}" class="btn btn-outline-secondary"><i class="bi bi-upload me-1"></i>Importa soci</a>
            <a href="{{ route('export-import.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-down-up me-1"></i>Export/Import</a>
        </div>
    </div>

    <p class="text-muted small">Gli import vengono conservati per {{ \App\Models\Importazione::MESI_CONSERVAZIONE }} mesi, poi cancellati insieme alle righe scartate.</p>

    @if ($importazioni->isEmpty())
        <div class="alert alert-info"><i class="bi bi-info-circle me-1"></i>Nessun import registrato.</div>
    @else
        <div class="card">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Data</th><th>Tipo</th><th>File</th><th>Utente</th>
                            <th class="text-end">Lette</th><th class="text-end">Create</th><th class="text-end">Aggiornate</th>
                            <th class="text-end">Invariate</th><th class="text-end">Non trovate</th><th class="text-end">Scartate</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($importazioni as $importazione)
                            <tr>
                                <td>{{ \App\Support\OraItaliana::di($importazione->created_at)?->format('d/m/Y H:i') }}</td>
                                <td>{{ $importazione->etichettaTipo() }}</td>
                                <td class="text-break">
                                    {{ $importazione->nome_file }}
                                    @unless ($importazione->stato === \App\Models\Importazione::STATO_COMPLETATA)
                                        <span class="badge bg-{{ $importazione->inCorso() ? 'info' : 'warning' }}">{{ $importazione->etichettaStato() }}</span>
                                    @endunless
                                </td>
                                <td>{{ $importazione->utente?->nome_completo ?? $importazione->utente?->email ?? '—' }}</td>
                                <td class="text-end">{{ $importazione->righe_lette }}</td>
                                <td class="text-end">{{ $importazione->create }}</td>
                                <td class="text-end">{{ $importazione->aggiornate }}</td>
                                <td class="text-end">{{ $importazione->invariate }}</td>
                                <td class="text-end">{{ $importazione->non_trovate }}</td>
                                <td class="text-end @if ($importazione->scartate > 0) text-danger fw-semibold @endif">{{ $importazione->scartate }}</td>
                                <td class="text-end"><a href="{{ route('importazioni.show', $importazione) }}" class="btn btn-sm btn-outline-primary">Dettaglio</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $importazioni->links() }}</div>
    @endif
@endsection
