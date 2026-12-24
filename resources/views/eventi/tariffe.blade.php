@extends('layouts.app')

@section('title', 'Tariffe: '.$evento->titolo)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom d-flex justify-content-between flex-wrap align-items-center gap-2">
    <div>
        <a href="{{ route('eventi.index') }}" class="small">Eventi</a>
        <h1 class="h2"><i class="bi bi-tags me-2"></i>Tariffe: {{ $evento->titolo }}</h1>
        <p class="text-muted mb-0">{{ $evento->data_evento->format('d/m/Y H:i') }}. Chi prenota sceglie quanti posti per ogni tariffa; gli extra si aggiungono ai posti e non ne occupano.</p>
    </div>
    @if ($altreDate > 0 && $tariffe->isNotEmpty())
        <form method="POST" action="{{ route('eventi.tariffe.copia', $evento) }}">@csrf<button type="submit" class="btn btn-outline-primary">Copia sulle altre date della serie ({{ $altreDate }})</button></form>
    @endif
</div>

@if ($tariffe->isEmpty())
    <div class="alert alert-info">Senza tariffe vale il prezzo unico dell'evento: {{ (float) $evento->prezzo > 0 ? '€ '.number_format((float) $evento->prezzo, 2, ',', '.').' a posto' : 'gratuito' }}.</div>
@endif

@foreach ($tariffe as $tariffa)
    <div class="card mb-2"><div class="card-body py-2 d-flex flex-wrap gap-2 align-items-end">
        <form method="POST" action="{{ route('eventi.tariffe.update', [$evento, $tariffa]) }}" class="row g-2 align-items-end flex-grow-1">
            @csrf @method('PUT')
            @include('eventi._tariffa', ['tariffa' => $tariffa])
            <div class="col-md-1"><div class="form-check"><input type="checkbox" class="form-check-input" id="attiva_{{ $tariffa->id }}" name="attiva" value="1" @checked($tariffa->attiva)><label class="form-check-label" for="attiva_{{ $tariffa->id }}">Attiva</label></div></div>
            <div class="col-md-2"><button type="submit" class="btn btn-outline-primary w-100">Salva</button></div>
        </form>
        <form method="POST" action="{{ route('eventi.tariffe.destroy', [$evento, $tariffa]) }}" data-conferma="Eliminare questa tariffa?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger" aria-label="Elimina {{ $tariffa->nome }}"><i class="bi bi-trash"></i></button></form>
    </div></div>
@endforeach

<div class="card my-4"><div class="card-header">Nuova tariffa</div>
    <form method="POST" action="{{ route('eventi.tariffe.store', $evento) }}" class="card-body row g-2 align-items-end">
        @csrf
        @include('eventi._tariffa', ['tariffa' => null])
        <div class="col-md-1"><div class="form-check"><input type="checkbox" class="form-check-input" id="extra" name="extra" value="1" @checked(old('extra'))><label class="form-check-label" for="extra">Extra</label></div></div>
        <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">Aggiungi</button></div>
    </form>
</div>
@endsection
