@extends('layouts.app')

@section('title', 'Carnet - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-ticket-perforated me-2"></i>Carnet</h1>
        <p class="text-muted mb-0">
            {{ $carnet->total() }} carnet. Si vendono dalla scheda del socio, tab {{ \App\Support\ModalitaAsdAttiva::per(session('associazione_id')) ? 'Sport' : 'Corsi' }};
            il check-in alle lezioni scala un ingresso.
        </p>
    </div>
</div>

<form method="GET" action="{{ route('carnet.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label class="visually-hidden" for="filtroStatoCarnet">Stato</label>
        <select class="form-select" id="filtroStatoCarnet" name="stato" data-invio-automatico>
            @foreach (\App\Models\Carnet::STATI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected($stato === $valore)>{{ $etichetta }}</option>
            @endforeach
            <option value="tutti" @selected(! array_key_exists($stato, \App\Models\Carnet::STATI))>Tutti</option>
        </select>
    </div>
    <div class="col-md-4">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" name="cerca" value="{{ $cerca }}" placeholder="Cerca per socio o carnet" aria-label="Cerca">
        </div>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-outline-primary">Cerca</button>
    </div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>Socio</th>
                <th>Carnet</th>
                <th class="text-end">Ingressi</th>
                <th>Scadenza</th>
                <th>Stato</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($carnet as $c)
                <tr>
                    <td>
                        @if ($c->socio)
                            <a href="{{ route('soci.show', [$c->socio, 'tab' => 'sport']) }}">{{ $c->socio->cognome }} {{ $c->socio->nome }}</a>
                            <span class="text-muted small">n. {{ $c->socio->numero_socio }}</span>
                        @else
                            —
                        @endif
                    </td>
                    <td>
                        <a href="{{ route('carnet.show', $c) }}">{{ $c->nome }}</a>
                        @if ($c->corso)<div class="small text-muted">{{ $c->corso->nome }}</div>@endif
                    </td>
                    <td class="text-end text-nowrap">{{ $c->ingressi_residui }} / {{ $c->ingressi_totali }}</td>
                    <td class="text-nowrap">{{ $c->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                    <td>@include('asd.carnet._badge', ['carnet' => $c])</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>Nessun carnet.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($carnet->hasPages())
    <div class="mt-3">{{ $carnet->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
