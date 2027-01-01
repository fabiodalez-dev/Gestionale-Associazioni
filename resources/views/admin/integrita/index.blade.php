@extends('layouts.app')

@section('title', 'Integrità dei dati')

@section('content')
<div class="page-head">
    <div>
        <div class="crumb">Sistema / <span>Integrità dei dati</span></div>
        <h1>Integrità dei dati</h1>
    </div>
</div>

<p class="text-muted">Controlli sui dati dell'associazione: record collegati a dati eliminati, doppioni, collegamenti rotti. Le anomalie riparabili si sistemano da qui; per le altre trovi cosa fare a mano.
    @if ($riepilogo)
        Ultimo controllo notturno: {{ \App\Support\OraItaliana::di(\Illuminate\Support\Carbon::parse($riepilogo['aggiornato_il']))->format('d/m/Y H:i') }}.
    @endif
</p>

@if ($anomalie === null)
    <div class="alert alert-info">Seleziona un'associazione per vedere e riparare le sue anomalie.</div>
@else
    <div class="d-flex flex-column gap-3">
        @foreach ($anomalie as $codice => $voce)
            <div class="card" data-regola="{{ $codice }}" data-conteggio="{{ $voce['conteggio'] }}">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                        <div>
                            <h2 class="h6 mb-1">{{ $voce['titolo'] }}</h2>
                            @if ($voce['conteggio'] === 0)
                                <span class="badge bg-success-subtle text-success-emphasis">Nessuna anomalia</span>
                            @else
                                <span class="badge bg-warning text-dark">{{ $voce['conteggio'] }} {{ $voce['conteggio'] === 1 ? 'anomalia' : 'anomalie' }}</span>
                            @endif
                        </div>
                        @if ($voce['conteggio'] > 0 && $voce['riparabile'])
                            <form method="POST" action="{{ route('integrita.ripara') }}" class="m-0" data-conferma="Riparare le anomalie «{{ $voce['titolo'] }}»?">
                                @csrf
                                <input type="hidden" name="codice" value="{{ $codice }}">
                                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-wrench me-1"></i>Ripara</button>
                            </form>
                        @endif
                    </div>
                    @if ($voce['esempi'] !== [])
                        <ul class="small mt-2 mb-1">
                            @foreach ($voce['esempi'] as $esempio)
                                <li>{{ $esempio }}</li>
                            @endforeach
                        </ul>
                        <p class="small text-muted mb-0">{{ $voce['istruzioni'] }}</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endif
@endsection
