@extends('area-soci.layouts.app')

@section('title', 'Le mie prenotazioni')

@section('content')
    <h1 class="h3 mb-4">Le mie prenotazioni</h1>
    <ul class="list-group mb-3">
        @forelse ($prenotazioni as $prenotazione)
            <li class="list-group-item d-flex flex-wrap gap-3 justify-content-between align-items-center">
                <div>
                    <strong>{{ $prenotazione->evento?->titolo ?? 'Evento archiviato' }}</strong>
                    <div>@include('pubblico.account._stato-badge')</div>
                </div>
                <div class="d-flex gap-2">
                    @if ($prenotazione->stato === \App\Models\Prenotazione::STATO_CONFERMATA)
                        <a class="btn btn-outline-primary" href="{{ route('area-soci.prenotazioni.biglietto', $prenotazione) }}">Biglietto</a>
                    @endif
                    @foreach ($prenotazione->pagamenti->whereNotNull('pagato_at') as $parte)
                        <a class="btn btn-outline-secondary" href="{{ route('area-soci.prenotazioni.ricevuta', [$prenotazione, 'pagamento' => $parte->id]) }}">Ricevuta {{ $parte->tipo }}</a>
                    @endforeach
                    @if ($prenotazione->pagata_at && $prenotazione->importo_totale > 0 && $prenotazione->pagamenti->isEmpty())
                        <a class="btn btn-outline-secondary" href="{{ route('area-soci.prenotazioni.ricevuta', $prenotazione) }}">Ricevuta</a>
                    @endif
                </div>
            </li>
        @empty
            <li class="list-group-item">Nessuna prenotazione.</li>
        @endforelse
    </ul>
    {{ $prenotazioni->links() }}
@endsection
