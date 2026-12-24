@extends('layouts.app')

@section('title', 'Registra un servizio')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Registra un servizio</h1>
    <p class="text-muted mb-0">Inquadra la tessera con il telefono oppure scrivi il codice.</p>
</div>
@include('beneficiari._menu')
<form method="GET" action="{{ route('beneficiari.consegna') }}" class="row g-2 align-items-end mb-4">
    <div class="col-8 col-sm-4"><label class="form-label" for="codice">Codice</label><input type="text" class="form-control @error('codice') is-invalid @enderror" id="codice" name="codice" maxlength="20" value="{{ $codice }}" required></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Apri</button></div>
</form>
@if ($beneficiario !== null)
    <div class="card"><div class="card-body">
        <h2 class="h5">{{ $beneficiario->codice }} <span class="text-muted fw-normal">{{ \App\Models\Beneficiario::TIPI[$beneficiario->tipo] ?? '' }}{{ $beneficiario->componenti > 1 ? ', '.$beneficiario->componenti.' persone' : '' }}</span></h2>
        @if ($ultimi->isNotEmpty())
            <p class="mb-1">Ultimi servizi:</p>
            <ul>@foreach ($ultimi as $u)<li>{{ $u->data->format('d/m/Y') }}, {{ $u->tipo?->nome }}, {{ rtrim(rtrim(number_format((float) $u->quantita, 2, ',', '.'), '0'), ',') }} {{ $u->tipo?->unita }}</li>@endforeach</ul>
        @endif
        @if ($tipi->isEmpty())
            <p class="mb-0">Prima serve almeno un servizio: @if ($schede)<a href="{{ route('beneficiari.numeri') }}">aggiungilo qui</a>.@else chiedi a chi gestisce le schede.@endif</p>
        @else
            <form method="POST" action="{{ route('beneficiari.interventi.store', $beneficiario) }}">
                @csrf
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="tipo_servizio_id">Servizio</label>
                        <select class="form-select" id="tipo_servizio_id" name="tipo_servizio_id" required>
                            @foreach ($tipi as $t)<option value="{{ $t->id }}" @selected(old('tipo_servizio_id') === $t->id)>{{ $t->nome }} ({{ $t->unita }})</option>@endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-3"><label class="form-label" for="quantita">Quantità</label><input type="number" class="form-control" id="quantita" name="quantita" min="0.01" step="0.01" value="{{ old('quantita', 1) }}" required></div>
                    <div class="col-6 col-md-3"><label class="form-label" for="data">Giorno</label><input type="date" class="form-control" id="data" name="data" value="{{ old('data', now('Europe/Rome')->toDateString()) }}" max="{{ now('Europe/Rome')->toDateString() }}" required></div>
                    @if ($progetti->isNotEmpty())
                        <div class="col-md-6"><label class="form-label" for="progetto_id">Progetto</label><select class="form-select" id="progetto_id" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected(old('progetto_id') === $p->id)>{{ $p->nome }}</option>@endforeach</select></div>
                    @endif
                    @if ($volontari->isNotEmpty())
                        <div class="col-md-6"><label class="form-label" for="socio_id">Volontario</label><select class="form-select" id="socio_id" name="socio_id"><option value="">Non indicato</option>@foreach ($volontari as $v)<option value="{{ $v->id }}" @selected(old('socio_id') === $v->id)>{{ $v->nome_completo }}</option>@endforeach</select></div>
                    @endif
                    @error('ripeti')
                        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input is-invalid" id="ripeti" name="ripeti" value="1"><label class="form-check-label" for="ripeti">Sì, è un altro servizio nello stesso giorno</label></div></div>
                    @enderror
                </div>
                <button type="submit" class="btn btn-primary mt-3">Registra</button>
            </form>
        @endif
    </div></div>
@endif
@endsection
