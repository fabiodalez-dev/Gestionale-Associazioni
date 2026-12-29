@extends('layouts.app')

@section('title', 'Appuntamenti')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar-check me-2"></i>Appuntamenti</h1>
</div>
@error('appuntamento')<div class="alert alert-danger">{{ $message }}</div>@enderror
@unless ($impostazioni->attivi)
    <div class="alert alert-info">Gli appuntamenti sono spenti: i soci non possono prenderne. Si accendono qui sotto.</div>
@endunless

<form method="GET" class="row g-2 mb-3">
    <div class="col-auto"><label class="visually-hidden" for="dal">Dal giorno</label><input type="date" class="form-control" id="dal" name="dal" value="{{ $dal->toDateString() }}"></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra da qui</button></div>
</form>

@forelse ($appuntamenti->groupBy(fn ($a) => $a->inizio->toDateString()) as $delGiorno)
    <h2 class="h5 mt-3">{{ $delGiorno->first()->inizio->locale('it')->isoFormat('dddd D MMMM YYYY') }}</h2>
    <div class="list-group">
        @foreach ($delGiorno as $a)
            <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="text-break">
                    <strong>{{ $a->inizio->format('H:i') }}</strong> {{ $a->socio?->nome_completo }}{{ $a->sede ? ' · '.$a->sede->nome : '' }}
                    @if ($a->motivo)<br><span class="text-muted">{{ $a->motivo }}</span>@endif
                    @if ($chiusi->has($a->id))<br><span class="text-danger">Quel giorno siete chiusi: {{ $chiusi[$a->id] }}</span>@endif
                </div>
                @if ($a->inizio->gt($adesso) && auth()->user()->can('segreteria.update'))
                    <form method="POST" action="{{ route('appuntamenti.annulla', $a) }}" class="d-flex flex-wrap gap-2" data-conferma="Annullare l'appuntamento? Il socio riceve un'email.">
                        @csrf
                        <input type="text" class="form-control form-control-sm w-auto" name="messaggio" maxlength="500" placeholder="Messaggio (facoltativo)" aria-label="Messaggio per {{ $a->socio?->nome_completo }}">
                        <button type="submit" class="btn btn-sm btn-outline-danger">Annulla</button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@empty
    <p class="text-muted">Nessun appuntamento.</p>
@endforelse
<div class="mt-3">{{ $appuntamenti->links('pagination::bootstrap-5') }}</div>

@can('impostazioni', \App\Models\RichiestaSegreteria::class)
<div class="card mt-4"><div class="card-body">
    <h2 class="h5">Quando ricevete</h2>
    @foreach ($fasce as $f)
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom py-2">
            <span>{{ ucfirst($f->nome) }}, {{ $f->durata }} minuti l'uno{{ $f->sede ? ' · '.$f->sede->nome : '' }}</span>
            <form method="POST" action="{{ route('appuntamenti.orari.destroy', $f) }}" data-conferma="Togliere questo orario? Gli appuntamenti già presi restano.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Togli</button></form>
        </div>
    @endforeach
    <form method="POST" action="{{ route('appuntamenti.orari.store') }}" class="row g-2 align-items-end mt-2">
        @csrf
        <div class="col-6 col-md-auto"><label class="form-label" for="giorno">Giorno</label><select class="form-select" id="giorno" name="giorno">@foreach (\App\Models\FasciaAppuntamento::GIORNI as $n => $g)<option value="{{ $n }}" @selected((int) old('giorno') === $n)>{{ ucfirst($g) }}</option>@endforeach</select></div>
        <div class="col-6 col-md-auto"><label class="form-label" for="dalle">Dalle</label><input type="time" class="form-control @error('dalle') is-invalid @enderror" id="dalle" name="dalle" required value="{{ old('dalle') }}"></div>
        <div class="col-6 col-md-auto"><label class="form-label" for="alle">Alle</label><input type="time" class="form-control @error('alle') is-invalid @enderror" id="alle" name="alle" required value="{{ old('alle') }}"></div>
        <div class="col-6 col-md-auto"><label class="form-label" for="durata">Minuti l'uno</label><input type="number" class="form-control @error('durata') is-invalid @enderror" id="durata" name="durata" min="5" max="240" required value="{{ old('durata', 20) }}"></div>
        @if ($sedi->isNotEmpty())
            <div class="col-12 col-md-auto"><label class="form-label" for="sede_id">Sede</label><select class="form-select" id="sede_id" name="sede_id"><option value="">Per tutti i soci</option>@foreach ($sedi as $s)<option value="{{ $s->id }}" @selected(old('sede_id') === $s->id)>{{ $s->nome }}</option>@endforeach</select></div>
        @endif
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Aggiungi</button></div>
        @foreach (['giorno', 'dalle', 'alle', 'durata', 'sede_id'] as $campo) @error($campo)<div class="col-12 text-danger small">{{ $message }}</div>@enderror @endforeach
    </form>
</div></div>
<div class="card mt-3"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    <form method="POST" action="{{ route('appuntamenti.impostazioni') }}">
        @csrf @method('PUT')
        <div class="form-check form-switch mb-3"><input type="checkbox" class="form-check-input" id="attivi" name="attivi" value="1" @checked($errors->any() ? old('attivi') : $impostazioni->attivi)><label class="form-check-label" for="attivi">I soci prendono appuntamento dalle loro pagine</label></div>
        <div class="row g-3 mb-3">
            @foreach (['preavviso' => ['Ore di preavviso', 0, 336], 'avanti' => ['Fino a quanti giorni avanti', 1, 60], 'massimo' => ['Appuntamenti insieme per socio', 1, 10]] as $campo => [$nome, $min, $max])
                <div class="col-md-4"><label class="form-label" for="{{ $campo }}">{{ $nome }}</label><input type="number" class="form-control @error($campo) is-invalid @enderror" id="{{ $campo }}" name="{{ $campo }}" min="{{ $min }}" max="{{ $max }}" required value="{{ old($campo, $impostazioni->{$campo}) }}">@error($campo)<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            @endforeach
        </div>
        <div class="mb-3"><label class="form-label" for="istruzioni">Dove si va e che cosa portare</label><textarea class="form-control @error('istruzioni') is-invalid @enderror" id="istruzioni" name="istruzioni" rows="2" maxlength="500">{{ old('istruzioni', $impostazioni->istruzioni) }}</textarea>@error('istruzioni')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
</div></div>
@endcan
@endsection
