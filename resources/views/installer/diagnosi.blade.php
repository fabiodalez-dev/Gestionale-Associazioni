@extends('installer.layout')

@section('title', 'Diagnosi')

@section('content')
    <h2>Diagnosi dell'installazione</h2>
    <p class="subtitle">Stato del wizard in sola lettura: per ogni anomalia trovi cosa fare. Nessun valore del <code>.env</code> viene mostrato.</p>

    @if ($altroBrowser ?? false)
        <div class="alert alert-warning mb-3" style="font-size: 0.8125rem;" id="avviso-altro-browser">
            <strong>Installazione in corso da un altro browser.</strong>
            Completala da lì oppure, se è stata interrotta, segui il rimedio indicato per il wizard in corso.
        </div>
    @endif

    @php($badge = ['ok' => ['bg-success', 'OK'], 'attenzione' => ['bg-warning text-dark', 'Attenzione'], 'errore' => ['bg-danger', 'Errore']])
    <ul class="check-list">
        @foreach ($controlli as $c)
            <li class="d-block" data-controllo="{{ $c['chiave'] }}" data-stato="{{ $c['stato'] }}">
                <div class="d-flex align-items-center justify-content-between gap-3">
                    <strong>{{ $c['titolo'] }}</strong>
                    <span class="badge {{ $badge[$c['stato']][0] }}">{{ $badge[$c['stato']][1] }}</span>
                </div>
                <div class="text-muted mt-1">{{ $c['descrizione'] }}</div>
                @if ($c['rimedio'] !== null)
                    <div class="mt-1"><i class="bi bi-arrow-return-right me-1"></i>{{ $c['rimedio'] }}</div>
                @endif
            </li>
        @endforeach
    </ul>

    <div class="d-flex gap-2 mt-4">
        <a href="{{ route('installer.diagnosi') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-clockwise me-1"></i>Ricontrolla</a>
        <a href="{{ route('installer.requirements') }}" class="btn btn-primary flex-fill">Torna al wizard</a>
    </div>
@endsection
