@extends('layouts.app')

@section('title', 'Conti e casse')

@php $euro = fn (float $v) => number_format($v, 2, ',', '.').' €'; @endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-safe me-2"></i>Conti e casse</h1>
    <p class="text-muted mb-0">Quanto c'è oggi in ogni posto in cui l'associazione tiene il denaro. <a href="{{ route('conti.accrediti.index') }}">Accrediti dei pagamenti online</a></p>
</div>

<div class="row g-3 mb-4">
    @forelse ($conti as $conto)
        <div class="col-md-4"><a href="{{ route('conti.show', $conto) }}" class="card h-100 text-decoration-none text-body" data-conto="{{ $conto->nome }}"><div class="card-body">
            <div class="small text-muted">{{ \App\Models\Conto::TIPI[$conto->tipo] ?? $conto->tipo }}{{ $conto->sede ? ', '.$conto->sede->nome : '' }}{{ $conto->attivo ? '' : ' (chiuso)' }}</div>
            <div class="fw-semibold">{{ $conto->nome }}</div>
            <div class="fs-4 {{ ($saldi[$conto->id] ?? 0) < 0 ? 'text-danger' : '' }}">{{ $euro($saldi[$conto->id] ?? 0) }}</div>
        </div></a></div>
    @empty
        <div class="col-12"><div class="alert alert-info mb-0">Aggiungi la cassa e il conto corrente con il saldo di partenza: da lì il gestionale tiene il conto da solo.</div></div>
    @endforelse
</div>

@if ($daAssegnare->isNotEmpty())
    <div class="card mb-4">
        <div class="card-header">Movimenti senza conto</div>
        <ul class="list-group list-group-flush">
            @foreach ($daAssegnare as $gruppo)
                <li class="list-group-item">
                    <form method="POST" action="{{ route('conti.assegna') }}" class="row g-2 align-items-center">
                        @csrf
                        <input type="hidden" name="metodo" value="{{ $gruppo->metodo }}">
                        <div class="col-md-5"><strong>{{ $gruppo->metodo ?? 'Senza metodo' }}</strong>: {{ $gruppo->numero == 1 ? '1 movimento' : $gruppo->numero.' movimenti' }} <a class="small" href="{{ route('prima-nota.index', ['conto_id' => 'nessuno']) }}">vedi</a></div>
                        <div class="col-md-4"><label class="visually-hidden" for="conto_{{ $loop->index }}">Conto</label><select class="form-select form-select-sm" id="conto_{{ $loop->index }}" name="conto_id" required><option value="">Scegli il conto</option>@foreach ($conti->where('attivo', true) as $conto)<option value="{{ $conto->id }}" @selected($gruppo->metodo !== null && in_array(mb_strtolower($gruppo->metodo), $conto->elencoMetodi(), true))>{{ $conto->nome }}</option>@endforeach</select></div>
                        <div class="col-md-3"><button type="submit" class="btn btn-sm btn-outline-primary">Assegna tutti</button></div>
                    </form>
                </li>
            @endforeach
        </ul>
        <div class="card-footer small text-muted">Si assegnano solo i movimenti dalla data del saldo iniziale del conto in poi. Quelli di una sede che ha un conto suo vanno assegnati a quel conto.</div>
    </div>
@endif

@can('create', \App\Models\Conto::class)
<div class="card mb-4"><div class="card-header">Nuovo conto</div>
    <form method="POST" action="{{ route('conti.store') }}" class="card-body">@csrf @include('economia.conti._campi', ['conto' => null])<button type="submit" class="btn btn-primary mt-3">Aggiungi conto</button></form>
</div>
@endcan
@endsection
