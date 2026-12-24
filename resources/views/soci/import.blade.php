@extends('layouts.app')

@section('title', 'Importa Soci - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-upload me-2"></i>Importa Soci da Excel/CSV</h1>
        <a href="{{ route('soci.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Torna alla lista</a>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <p class="text-muted">
                Carica un file <strong>.xlsx</strong>, <strong>.xls</strong> o <strong>.csv</strong> con una riga di intestazione.
                Al passo successivo scegli in quale campo del socio importare ogni colonna: le intestazioni più comuni,
                in italiano o in inglese (per esempio <code>Cognome</code>/<code>Last name</code>, <code>C.F.</code>/<code>Tax code</code>,
                <code>E-mail</code>), vengono riconosciute da sole, così come i nomi dei campi personalizzati.
                Sono obbligatori nome, cognome ed email; l'email può mancare se c'è il codice fiscale o il numero socio. Una riga che corrisponde a un socio già presente (per codice fiscale, email o numero socio) lo aggiorna con le sole celle non vuote: reimportare lo stesso file non crea doppioni. Le righe non valide vengono saltate e riportate sotto.
            </p>
            <form method="POST" action="{{ route('soci.import.store') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-6">
                    <label class="form-label" for="file">File *</label>
                    <input type="file" class="form-control" id="file" name="file" accept=".xlsx,.xls,.csv,.txt" required>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-upload me-1"></i>Carica e mappa le colonne</button>
                </div>
            </form>
        </div>
    </div>

    @if (session('import_report'))
        @php $report = session('import_report'); @endphp
        <div class="card">
            <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-clipboard-data me-1"></i>Report import</span>
                @if (session('importazione_id'))
                    <a href="{{ route('importazioni.show', session('importazione_id')) }}" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-clock-history me-1"></i>Dettaglio nello storico importazioni
                    </a>
                @endif
            </div>
            <div class="card-body">
                <p>
                    <span class="badge bg-success">{{ $report['creati'] }} creati</span>
                    <span class="badge bg-primary">{{ $report['aggiornati'] }} aggiornati</span>
                    <span class="badge bg-secondary">{{ $report['invariati'] }} invariati</span>
                    <span class="badge bg-{{ count($report['errori']) > 0 ? 'danger' : 'secondary' }}">{{ count($report['errori']) }} righe scartate</span>
                </p>
                @if (count($report['errori']) > 0)
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead><tr><th style="width:100px">Riga</th><th>Errori</th></tr></thead>
                            <tbody>
                                @foreach ($report['errori'] as $errore)
                                    <tr>
                                        <td>{{ $errore['riga'] }}</td>
                                        <td>
                                            <ul class="mb-0 ps-3">
                                                @foreach ($errore['errori'] as $messaggio)
                                                    <li>{{ $messaggio }}</li>
                                                @endforeach
                                            </ul>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if (count($report['avvisi'] ?? []) > 0)
                    <h2 class="h6 mt-3"><i class="bi bi-exclamation-circle text-warning me-1"></i>Dati da controllare (righe importate)</h2>
                    <ul class="small mb-0">
                        @foreach ($report['avvisi'] as $avviso)
                            <li>Riga {{ $avviso['riga'] }}: {{ implode(' ', $avviso['avvisi']) }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    @endif
@endsection
