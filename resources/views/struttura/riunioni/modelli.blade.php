@extends('layouts.app')

@section('title', 'Modelli di delibera')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('riunioni.index') }}"><i class="bi bi-arrow-left me-1"></i>Riunioni e assemblee</a>
    <h1 class="h2">Modelli di delibera</h1>
    <p class="text-muted mb-0">Si scelgono nel punto all'ordine del giorno. Quando generi il verbale il testo entra già con i dati della riunione; quello che il gestionale non sa resta da completare. Controlla sempre che il testo segua il tuo statuto.</p>
</div>

@include('partials.flash')
@if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

<details class="mb-3">
    <summary>Segnaposto che puoi usare</summary>
    <ul class="small mt-2">@foreach ($segnaposti as $nome => $spiegazione)<li><code>{{ '{'.'{'.$nome.'}'.'}' }}</code>: {{ $spiegazione }}</li>@endforeach</ul>
</details>

@foreach ($modelli as $chiave => $modello)
    @php $scritto = old('chiave') === (string) $chiave; @endphp
    <div class="card mb-3"><div class="card-body">
        <form method="POST" action="{{ route('modelli-delibera.update', $chiave) }}">
            @csrf @method('PUT')
            <input type="hidden" name="chiave" value="{{ $chiave }}">
            <div class="mb-2"><label class="form-label" for="nome-{{ $chiave }}">Nome</label><input type="text" class="form-control" id="nome-{{ $chiave }}" name="nome" maxlength="150" required value="{{ $scritto ? old('nome') : $modello['nome'] }}"></div>
            <div class="mb-2"><label class="form-label" for="testo-{{ $chiave }}">Testo</label><textarea class="form-control" id="testo-{{ $chiave }}" name="testo" rows="4" maxlength="10000" required>{{ $scritto ? old('testo') : $modello['testo'] }}</textarea></div>
            @can('update', $campione)<button type="submit" class="btn btn-primary btn-sm">Salva</button>@endcan
        </form>
        @if (($modello['cambiato'] || ! $modello['predefinito']) && auth()->user()?->can($modello['predefinito'] ? 'update' : 'delete', $campione))
            <form method="POST" action="{{ route('modelli-delibera.destroy', $chiave) }}" class="mt-2" data-conferma="{{ $modello['predefinito'] ? 'Rimettere il testo predefinito? Le tue modifiche si perdono.' : 'Eliminare il modello? I verbali già scritti non cambiano.' }}">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-outline-danger btn-sm">{{ $modello['predefinito'] ? 'Rimetti il testo predefinito' : 'Elimina' }}</button>
            </form>
        @endif
    </div></div>
@endforeach

@can('create', \App\Models\ModelloDelibera::class)
<h2 class="h5">Nuovo modello</h2>
<form method="POST" action="{{ route('modelli-delibera.store') }}" class="mb-4">
    @csrf
    <div class="mb-2"><label class="form-label" for="nome-nuovo">Nome</label><input type="text" class="form-control" id="nome-nuovo" name="nome" maxlength="150" required value="{{ old('chiave') === null ? old('nome') : '' }}"></div>
    <div class="mb-2"><label class="form-label" for="testo-nuovo">Testo</label><textarea class="form-control" id="testo-nuovo" name="testo" rows="4" maxlength="10000" required>{{ old('chiave') === null ? old('testo') : '' }}</textarea></div>
    <button type="submit" class="btn btn-primary">Aggiungi</button>
</form>
@endcan
@endsection
