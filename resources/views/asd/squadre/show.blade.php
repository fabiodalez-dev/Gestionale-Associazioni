@extends('layouts.app')

@section('title', $squadra->nome.' - '.session('app_name', config('app.name')))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('squadre.index') }}"><i class="bi bi-arrow-left me-1"></i>Squadre</a>
    <h1 class="h2">{{ $squadra->nome }} @unless ($squadra->attiva)<span class="badge bg-secondary">Non attiva</span>@endunless</h1>
    <p class="text-muted mb-0">{{ implode(' · ', array_filter([$squadra->disciplina, $squadra->categoria])) }}</p>
    <div class="mt-2">@include('email._scrivi-iscritti', ['tipo' => 'squadra', 'record' => $squadra])</div>
</div>
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

<h2 class="h5">In squadra</h2>
@if ($membri->isEmpty())
    <p class="text-muted">Nessuno per ora.</p>
@else
    <ul class="list-group mb-3">
        @foreach ($membri as $membro)
            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>
                    <a href="{{ route('soci.show', $membro->socio_id) }}">{{ $membro->socio->cognome }} {{ $membro->socio->nome }}</a>
                    @foreach ($avvisi[$membro->socio_id] ?? [] as $avviso)<span class="badge bg-warning">{{ $avviso }}</span>@endforeach
                    @cannot('update', $squadra)<span class="small text-muted">{{ \App\Models\SquadraMembro::RUOLI[$membro->ruolo] ?? $membro->ruolo }}{{ $membro->maglia !== null ? ', maglia '.$membro->maglia : '' }}</span>@endcannot
                </span>
                @can('update', $squadra)
                    <span class="d-flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('squadre.membri.update', [$squadra, $membro->id]) }}" class="d-flex gap-2">
                            @csrf @method('PUT')
                            <select class="form-select form-select-sm w-auto" name="ruolo" aria-label="Ruolo di {{ $membro->socio->nome_completo }}">@foreach (\App\Models\SquadraMembro::RUOLI as $valore => $nome)<option value="{{ $valore }}" @selected($membro->ruolo === $valore)>{{ $nome }}</option>@endforeach</select>
                            <input type="number" class="form-control form-control-sm" style="width: 5.5rem" name="maglia" min="0" max="999" value="{{ $membro->maglia }}" placeholder="Maglia" aria-label="Maglia di {{ $membro->socio->nome_completo }}">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Salva</button>
                        </form>
                        <form method="POST" action="{{ route('squadre.membri.destroy', [$squadra, $membro->id]) }}" data-conferma="Togliere {{ $membro->socio->nome_completo }} dalla squadra? Esce anche dalle gare in arrivo.">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger btn-sm">Togli</button>
                        </form>
                    </span>
                @endcan
            </li>
        @endforeach
    </ul>
@endif

@can('update', $squadra)
    <form method="POST" action="{{ route('squadre.membri.store', $squadra) }}" class="card mb-4">
        @csrf
        <div class="card-body row g-2 align-items-end">
            <div class="col-md-5"><label class="form-label" for="membro-socio">Aggiungi un socio</label><select class="form-select" id="membro-socio" name="socio_id" required><option value="">Scegli</option>@foreach ($soci as $socio)<option value="{{ $socio->id }}" @selected(old('socio_id') === $socio->id)>{{ $socio->cognome }} {{ $socio->nome }} (n. {{ $socio->numero_socio }})</option>@endforeach</select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="membro-ruolo">Ruolo</label><select class="form-select" id="membro-ruolo" name="ruolo">@foreach (\App\Models\SquadraMembro::RUOLI as $valore => $nome)<option value="{{ $valore }}" @selected(old('ruolo') === $valore)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-6 col-md-2"><label class="form-label" for="membro-maglia">Maglia</label><input type="number" class="form-control" id="membro-maglia" name="maglia" min="0" max="999" value="{{ old('maglia') }}"></div>
            <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">Aggiungi</button></div>
            <p class="small text-muted mb-0">Allenatori e dirigenti convocano anche dalla loro area soci e vedono se il certificato e il tesseramento degli atleti sono validi.</p>
        </div>
    </form>
@endcan

<h2 class="h5">Gare</h2>
@include('asd.squadre._gare', ['rotta' => 'convocazioni.show'])
{{ $gare->links() }}

@can('update', $squadra)
    @if ($squadra->attiva && $membri->contains('ruolo', 'atleta'))
        <h2 class="h5 mt-4">Nuova convocazione</h2>
        @include('asd.squadre._modulo', ['azione' => route('squadre.convocazioni.store', $squadra), 'convocazione' => null, 'atleti' => $membri->where('ruolo', 'atleta'), 'gia' => []])
    @endif

    <h2 class="h5 mt-4">Dati della squadra</h2>
    <form method="POST" action="{{ route('squadre.update', $squadra) }}" class="row g-2 align-items-end mb-3">
        @csrf @method('PUT')
        @include('asd.squadre._campi')
        <div class="col-md-2"><div class="form-check"><input type="checkbox" class="form-check-input" id="squadra-attiva" name="attiva" value="1" @checked($squadra->attiva)><label class="form-check-label" for="squadra-attiva">Attiva</label></div></div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
    </form>
@endcan
@can('delete', $squadra)
    <form method="POST" action="{{ route('squadre.destroy', $squadra) }}" data-conferma="Eliminare la squadra?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger btn-sm">Elimina la squadra</button></form>
@endcan
@endsection
