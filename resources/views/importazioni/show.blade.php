@extends('layouts.app')

@section('title', 'Dettaglio importazione - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-file-earmark-spreadsheet me-2"></i>{{ $importazione->etichettaTipo() }}: {{ $importazione->nome_file }}</h1>
        <a href="{{ route('importazioni.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Storico importazioni</a>
    </div>

    <p class="text-muted">
        {{ \App\Support\OraItaliana::di($importazione->created_at)?->format('d/m/Y H:i') }}
        — {{ $importazione->utente?->nome_completo ?? $importazione->utente?->email ?? 'utente non più presente' }}
        — durata {{ number_format($importazione->durata_ms / 1000, 2, ',', '.') }} s
    </p>

    @if ($importazione->inCorso())
        <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-hourglass-split me-1"></i>Import a blocchi in corso: {{ $importazione->percentuale() }}% del file.</span>
            @if ($importazione->utente_id === auth()->id())
                <a href="{{ route('soci.import.avanzamento', $importazione) }}" class="btn btn-sm btn-primary">Riprendi</a>
            @endif
        </div>
    @elseif ($importazione->stato === \App\Models\Importazione::STATO_INTERROTTA)
        <div class="alert alert-warning"><i class="bi bi-stop-circle me-1"></i>Import interrotto alla riga {{ max(1, $importazione->riga_successiva - 1) }} del file: le righe successive non sono state importate.</div>
    @endif

    <div class="row g-3 mb-3">
        @foreach (['righe_lette' => ['Righe lette', ''], 'create' => ['Create', 'text-success'], 'aggiornate' => ['Aggiornate', 'text-primary'], 'invariate' => ['Invariate', 'text-muted'], 'non_trovate' => ['Non trovate', 'text-warning'], 'scartate' => ['Scartate', 'text-danger']] as $campo => [$etichetta, $colore])
            <div class="col-6 col-md-2">
                <div class="card text-center"><div class="card-body">
                    <div class="h3 mb-0 {{ $colore }}">{{ $importazione->{$campo} }}</div>
                    <div class="text-muted small">{{ $etichetta }}</div>
                </div></div>
            </div>
        @endforeach
    </div>

    @if ($importazione->avvisi() !== [])
        <div class="card mb-3 border-warning">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Dati diversi dal codice fiscale ({{ count($importazione->avvisi()) }} righe importate comunque): controlla le schede dei soci</div>
            <ul class="list-group list-group-flush">
                @foreach ($importazione->avvisi() as $avviso)
                    <li class="list-group-item small">Riga {{ $avviso['riga'] }}: {{ implode(' ', $avviso['avvisi']) }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($errori->total() > 0)
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-exclamation-triangle me-2"></i>Righe con problemi</span>
                <a href="{{ route('importazioni.errori-csv', $importazione) }}" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-download me-1"></i>Scarica le righe scartate (CSV) da correggere e reimportare
                </a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th style="width:80px">Riga</th><th>Colonna</th><th>Valore</th><th>Motivo</th></tr></thead>
                    <tbody>
                        @foreach ($errori as $errore)
                            <tr>
                                <td>{{ $errore->riga }}</td>
                                <td>{{ $errore->colonna ?? 'intera riga' }}</td>
                                <td class="text-break"><code>{{ $errore->valore ?? '' }}</code></td>
                                <td>{{ $errore->motivo }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        {{ $errori->links() }}
    @else
        <div class="alert alert-success"><i class="bi bi-check-circle me-1"></i>Nessuna riga scartata.</div>
    @endif
@endsection
