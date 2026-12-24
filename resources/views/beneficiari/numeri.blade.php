@extends('layouts.app')

@section('title', 'Servizi erogati')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2 mb-0">Servizi erogati</h1>
        <p class="text-muted mb-0">Numeri senza persone, per rendiconti, bandi e bilancio sociale.</p>
    </div>
    <a href="{{ route('beneficiari.export', ['dal' => $dal, 'al' => $al] + array_filter(['progetto' => $progettoId, 'bando' => $bandoId])) }}" class="btn btn-outline-secondary">Scarica CSV</a>
</div>
@include('beneficiari._menu')
<form method="GET" action="{{ route('beneficiari.numeri') }}" class="row g-2 align-items-end mb-4">
    <div class="col-6 col-md-2"><label class="form-label" for="dal">Dal</label><input type="date" class="form-control" id="dal" name="dal" value="{{ $dal }}"></div>
    <div class="col-6 col-md-2"><label class="form-label" for="al">Al</label><input type="date" class="form-control" id="al" name="al" value="{{ $al }}"></div>
    @if ($progetti->isNotEmpty())
        <div class="col-md-3"><label class="form-label" for="progetto">Progetto</label><select class="form-select" id="progetto" name="progetto"><option value="">Tutti</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected($progettoId === $p->id)>{{ $p->nome }}</option>@endforeach</select></div>
    @endif
    @if ($bandi->isNotEmpty())
        <input type="hidden" name="bando_prima" value="{{ $bandoId }}">
        <div class="col-md-3"><label class="form-label" for="bando">Bando</label><select class="form-select" id="bando" name="bando"><option value="">Nessuno</option>@foreach ($bandi as $b)<option value="{{ $b->id }}" @selected($bandoId === $b->id)>{{ $b->titolo }}</option>@endforeach</select></div>
    @endif
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra</button></div>
</form>
@if ($riepilogo['servizi'] === [])
    <p class="text-muted">Nessun servizio nel periodo.</p>
@else
    <p>{{ $riepilogo['interventi'] }} interventi per {{ $riepilogo['beneficiari'] }} beneficiari, {{ $riepilogo['persone'] }} persone contando i nuclei.</p>
    <div class="table-responsive mb-2">
        <table class="table align-middle">
            <thead><tr><th>Servizio</th><th>Interventi</th><th>Quantità</th><th>Beneficiari</th><th>Persone</th></tr></thead>
            <tbody>
                @foreach ($riepilogo['servizi'] as $s)
                    <tr><td>{{ $s['nome'] }}</td><td>{{ $s['interventi'] }}</td><td>{{ rtrim(rtrim(number_format($s['quantita'], 2, ',', '.'), '0'), ',') }} {{ $s['unita'] }}</td><td>{{ $s['beneficiari'] }}</td><td>{{ $s['persone'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="text-muted">Nel CSV e nel bilancio sociale i servizi con meno di {{ \App\Services\Beneficiari\ServiziErogati::SOGLIA }} beneficiari non mostrano quanti sono: qualcuno potrebbe riconoscerli.</p>
@endif

<h2 class="h5 mt-4">Servizi dell'associazione</h2>
@foreach ($tipi as $t)
    <form method="POST" action="{{ route('beneficiari.tipi.update', $t) }}" class="row g-2 align-items-end mb-2">
        @csrf @method('PUT')
        <div class="col-md-4"><label class="form-label" for="nome_{{ $t->id }}">Nome</label><input type="text" class="form-control" id="nome_{{ $t->id }}" name="nome" maxlength="100" value="{{ $t->nome }}" required></div>
        <div class="col-6 col-md-2"><label class="form-label" for="unita_{{ $t->id }}">Unità</label><input type="text" class="form-control" id="unita_{{ $t->id }}" name="unita" maxlength="30" value="{{ $t->unita }}" required></div>
        <div class="col-auto"><div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="attivo_{{ $t->id }}" name="attivo" value="1" @checked($t->attivo)><label class="form-check-label" for="attivo_{{ $t->id }}">In uso</label></div></div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-secondary">Salva</button></div>
    </form>
@endforeach
<form method="POST" action="{{ route('beneficiari.tipi.store') }}" class="row g-2 align-items-end">
    @csrf
    <div class="col-md-4"><label class="form-label" for="nome_nuovo">Nuovo servizio</label><input type="text" class="form-control" id="nome_nuovo" name="nome" maxlength="100" placeholder="Pacco alimentare" required></div>
    <div class="col-6 col-md-2"><label class="form-label" for="unita_nuovo">Unità</label><input type="text" class="form-control" id="unita_nuovo" name="unita" maxlength="30" placeholder="pacchi" required></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Aggiungi</button></div>
</form>
@endsection
