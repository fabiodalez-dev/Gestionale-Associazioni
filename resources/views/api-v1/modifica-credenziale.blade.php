@extends('layouts.app')

@section('title', $titolo)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">{{ $titolo }}</h1>
    <p class="text-muted mb-0">Il segreto non cambia: i programmi che lo usano vanno avanti, con i nuovi permessi da subito.</p>
</div>
@if ($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $errore)<li>{{ $errore }}</li>@endforeach</ul></div>
@endif
<form method="POST" action="{{ $azione }}" class="card mb-4"><div class="card-body">
    @csrf @method('PUT')
    <div class="mb-3">
        <label for="nome" class="form-label">Nome <span class="text-danger">*</span></label>
        <input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $nome) }}" required maxlength="255">
    </div>
    @include('api-v1._permessi', ['prefisso' => 'permesso', 'selezionati' => old($campo, $selezionati), 'mostraAssociazioni' => false])
    <div class="mb-3">
        <label for="scadenza" class="form-label">Scadenza (opzionale)</label>
        <input type="date" class="form-control" id="scadenza" name="scadenza" value="{{ old('scadenza', $scadenza) }}" @if ($scadenzaMassima) max="{{ $scadenzaMassima }}" @endif>
        @if ($scadenzaMassima)<div class="form-text">Al massimo il {{ \Illuminate\Support\Carbon::parse($scadenzaMassima)->format('d/m/Y') }}, un anno dalla creazione. Vuota vale quella data.</div>@endif
    </div>
    <button type="submit" class="btn btn-primary">Salva</button>
    <a href="{{ route('api-keys.index') }}" class="btn btn-outline-secondary">Annulla</a>
</div></form>
@endsection
