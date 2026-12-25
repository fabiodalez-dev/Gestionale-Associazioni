@extends('layouts.app')

@section('title', 'Movimento ricorrente')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-break"><i class="bi bi-calendar2-range me-2"></i>{{ $voce->descrizione }}</h1>
    <p class="text-muted mb-0">Le modifiche valgono dalla prossima data e per quelle ancora da registrare. I movimenti già in prima nota non cambiano.</p>
</div>
<div class="card"><form method="POST" action="{{ route('movimenti-ricorrenti.update', $voce) }}" class="card-body">
    @csrf @method('PUT')
    @include('economia.ricorrenti._campi')
    <div class="d-flex flex-wrap gap-2 mt-3"><button type="submit" class="btn btn-primary">Salva</button><a href="{{ route('movimenti-ricorrenti.index') }}" class="btn btn-outline-secondary">Annulla</a></div>
</form></div>
@endsection
