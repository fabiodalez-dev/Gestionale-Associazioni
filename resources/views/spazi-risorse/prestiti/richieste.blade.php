@extends('layouts.app')

@section('title', 'Prestiti chiesti dai soci')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Prestiti chiesti dai soci</h1>
    <a href="{{ route('prestiti.index') }}" class="btn btn-outline-secondary">Tutti i prestiti</a>
</div>
@error('prestito')<div class="alert alert-danger">{{ $message }}</div>@enderror

@if ($daRitirare->isNotEmpty())
    <h2 class="h5">Pronti da ritirare</h2>
    <div class="list-group mb-4">
        @foreach ($daRitirare as $r)
            <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><strong>{{ $r->attrezzatura?->nome }}</strong><br>{{ $r->socio?->nome_completo }}</span>
                @can('create', \App\Models\PrestitoAttrezzatura::class)
                <span class="d-flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('prestiti.richieste.consegna', $r) }}">@csrf<button type="submit" class="btn btn-sm btn-primary">Consegnato</button></form>
                    <form method="POST" action="{{ route('prestiti.richieste.rifiuta', $r) }}" data-conferma="Liberare il pezzo? Il socio riceve un'email.">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Non ritirato</button></form>
                </span>
                @endcan
            </div>
        @endforeach
    </div>
@endif

<h2 class="h5">Da decidere</h2>
@forelse ($inAttesa as $gruppo)
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between flex-wrap gap-2">
            <a href="{{ route('attrezzature.show', $gruppo['bene']) }}">{{ $gruppo['bene']->nome }}</a>
            <span class="{{ $gruppo['liberi'] > 0 ? 'text-success' : 'text-muted' }}">{{ $gruppo['liberi'] > 0 ? ($gruppo['liberi'] === 1 ? 'Un pezzo libero' : $gruppo['liberi'].' pezzi liberi') : 'Nessun pezzo libero' }}</span>
        </div>
        <ol class="list-group list-group-flush list-group-numbered">
            @foreach ($gruppo['fila'] as $r)
                <li class="list-group-item d-flex flex-wrap gap-2">
                    <div class="flex-grow-1 text-break">{{ $r->socio?->nome_completo }} <span class="text-muted small">dal {{ $r->created_at->timezone('Europe/Rome')->format('d/m/Y') }}</span>@if ($r->nota)<br>{{ $r->nota }}@endif</div>
                    @can('create', \App\Models\PrestitoAttrezzatura::class)
                    <form method="POST" action="{{ route('prestiti.richieste.approva', $r) }}" class="d-flex flex-wrap gap-2">
                        @csrf
                        <input type="text" class="form-control form-control-sm w-auto" name="risposta" maxlength="500" placeholder="Quando e dove ritirare" aria-label="Messaggio per {{ $r->socio?->nome_completo }}">
                        <button type="submit" class="btn btn-sm btn-primary" @disabled($gruppo['liberi'] < 1)>Approva</button>
                        <button type="submit" class="btn btn-sm btn-outline-secondary" formaction="{{ route('prestiti.richieste.rifiuta', $r) }}">Rifiuta</button>
                    </form>
                    @endcan
                </li>
            @endforeach
        </ol>
    </div>
@empty
    <p class="text-muted">{{ $impostazioni->attivi ? 'Nessuna richiesta in attesa.' : 'I soci non possono ancora chiedere prestiti dalle loro pagine.' }}</p>
@endforelse

@if ($puoConfigurare)
<div class="card mt-4"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    @if ($categorie === [])
        <p class="mb-0">Per farlo partire servono beni con una categoria: scrivila nell'<a href="{{ route('attrezzature.index') }}">inventario</a> (libri, giochi, tende…).</p>
    @else
    <form method="POST" action="{{ route('prestiti.richieste.impostazioni') }}">
        @csrf @method('PUT')
        <div class="form-check form-switch mb-3"><input type="checkbox" class="form-check-input" id="attivi" name="attivi" value="1" @checked($errors->any() ? old('attivi') : $impostazioni->attivi)><label class="form-check-label" for="attivi">I soci vedono che cosa c'è e chiedono i prestiti dalle loro pagine</label></div>
        <fieldset class="mb-3">
            <legend class="form-label fs-6">Categorie che i soci vedono</legend>
            @foreach ($categorie as $n => $c)
                <div class="form-check form-check-inline"><input type="checkbox" class="form-check-input" id="cat-{{ $n }}" name="categorie[]" value="{{ $c }}" @checked(in_array($c, (array) old('categorie', $impostazioni->categorie), true))><label class="form-check-label" for="cat-{{ $n }}">{{ $c }}</label></div>
            @endforeach
            @error('categorie')<div class="text-danger small">{{ $message }}</div>@enderror
            <div class="form-text">I beni fuori uso e i mezzi non compaiono mai.</div>
        </fieldset>
        <div class="row g-3 mb-3">
            @foreach (['giorni' => ['Giorni di prestito', 1, 365], 'massimo' => ['Prestiti insieme per socio', 1, 50], 'proroghe' => ['Proroghe che il socio fa da solo', 0, 10]] as $campo => [$nome, $min, $max])
                <div class="col-md-4"><label class="form-label" for="{{ $campo }}">{{ $nome }}</label><input type="number" class="form-control @error($campo) is-invalid @enderror" id="{{ $campo }}" name="{{ $campo }}" min="{{ $min }}" max="{{ $max }}" required value="{{ old($campo, $impostazioni->{$campo}) }}">@error($campo)<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            @endforeach
        </div>
        <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="blocca_ritardo" name="blocca_ritardo" value="1" @checked($errors->any() ? old('blocca_ritardo') : $impostazioni->blocca_ritardo)><label class="form-check-label" for="blocca_ritardo">Chi ha un prestito in ritardo non può chiederne altri</label></div>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
    @endif
</div></div>
@endif
@endsection
