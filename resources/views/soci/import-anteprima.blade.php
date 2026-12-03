@extends('layouts.app')

@section('title', 'Anteprima import soci - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-search me-2"></i>Anteprima import: {{ $nomeFile }}</h1>
        <a href="{{ route('soci.import') }}" class="btn btn-outline-secondary"><i class="bi bi-x-lg me-1"></i>Annulla</a>
    </div>

    <div class="row g-3 mb-3">
        @foreach ($totali as $azione => $totale)
            <div class="col-6 col-md-3">
                <div class="card text-center"><div class="card-body">
                    <div class="h3 mb-0 text-{{ $azioni[$azione]['colore'] }}">{{ $totale }}</div>
                    <div class="text-muted small">{{ $azioni[$azione]['totale'] }}</div>
                </div></div>
            </div>
        @endforeach
        <div class="col-6 col-md-3">
            <div class="card text-center"><div class="card-body">
                <div class="h3 mb-0">{{ $righeLette }}</div>
                <div class="text-muted small">Righe lette dal file</div>
            </div></div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-table me-2"></i>
            @if ($righeLette > count($righe))
                Prime {{ count($righe) }} righe di {{ $righeLette }}
            @else
                Righe del file
            @endif
            @if ($parziale ?? false)
                <span class="text-muted small ms-2">Il file è lungo: i totali sopra valgono per le prime {{ number_format(\App\Http\Controllers\Soci\ImportSociController::ANTEPRIMA_MAX_RIGHE, 0, ',', '.') }} righe. Le altre vengono controllate durante l'import, con le stesse regole.</span>
            @else
                <span class="text-muted small ms-2">I totali sopra valgono per tutto il file.</span>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0">
                <thead>
                    <tr>
                        <th>Riga</th>
                        <th>Azione</th>
                        @foreach ($colonne as $etichetta)
                            <th>{{ $etichetta }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($righe as $riga)
                        <tr>
                            <td>{{ $riga['riga'] }}</td>
                            <td>
                                <span class="badge bg-{{ $azioni[$riga['azione']]['colore'] }}">{{ $azioni[$riga['azione']]['badge'] }}</span>
                                @foreach ($riga['errori']['_riga'] ?? [] as $messaggio)
                                    <div class="small text-danger">{{ $messaggio }}</div>
                                @endforeach
                                @foreach ($riga['avvisi'] ?? [] as $avviso)
                                    <div class="small text-warning-emphasis">{{ $avviso }}</div>
                                @endforeach
                            </td>
                            @foreach ($colonne as $campo => $etichetta)
                                @php $errori = $riga['errori'][$campo] ?? []; @endphp
                                <td @class(['table-danger' => $errori !== []])>
                                    {{ $riga['grezzi'][$campo] ?? '' }}
                                    @foreach ($errori as $messaggio)
                                        <div class="small text-danger">{{ $messaggio }}</div>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <form method="POST" action="{{ route('soci.import.conferma') }}" class="mb-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <button type="submit" class="btn btn-primary" @disabled($totaleDaScrivere === 0 && ! ($parziale ?? false))>
            <i class="bi bi-check-lg me-1"></i>Conferma import
        </button>
        <a href="{{ route('soci.import') }}" class="btn btn-outline-secondary ms-2">Annulla</a>
    </form>
@endsection
