@extends('layouts.app')

@section('title', 'Catalogo delle abilitazioni - '.session('app_name', config('app.name')))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('abilitazioni.index') }}"><i class="bi bi-arrow-left me-1"></i>Formazione e abilitazioni</a>
    <h1 class="h2">Catalogo e requisiti</h1>
    <p class="text-muted mb-0">Durate e requisiti li decide l'associazione. Quando si assegna un turno o un corso a chi non ha un requisito compare un avviso, ma l'assegnazione resta possibile.</p>
</div>

@can('create', \App\Models\TipoAbilitazione::class)
    <form method="POST" action="{{ route('abilitazioni.tipi.store') }}" class="card mb-3">
        @csrf
        <div class="card-body row g-2 align-items-end">
            <h2 class="h5">Nuova abilitazione</h2>
            <div class="col-md-5">
                <label class="form-label" for="nome">Nome</label>
                <input type="text" class="form-control" id="nome" name="nome" value="{{ old('_tipo') ? '' : old('nome') }}" maxlength="150" required>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="durata_mesi">Durata in mesi</label>
                <input type="number" class="form-control" id="durata_mesi" name="durata_mesi" value="{{ old('_tipo') ? '' : old('durata_mesi') }}" min="1" max="600">
            </div>
            @if ($riservate)
                <div class="col-md-3 form-check ms-2 mb-2">
                    <input type="checkbox" class="form-check-input" id="riservata" name="riservata" value="1" @checked(! old('_tipo') && old('riservata'))>
                    <label class="form-check-label" for="riservata">Riservata (es. casellario)</label>
                </div>
            @endif
            <div class="col-auto"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
    <form method="POST" action="{{ route('abilitazioni.tipi.tipiche') }}" class="mb-3">
        @csrf
        <button type="submit" class="btn btn-outline-secondary btn-sm">Aggiungi le voci tipiche</button>
        <span class="small text-muted">{{ implode(', ', array_keys($riservate ? \App\Models\TipoAbilitazione::TIPICHE : array_filter(\App\Models\TipoAbilitazione::TIPICHE, fn ($r) => ! $r))) }}. Sono esempi da adattare, non un elenco di obblighi.</span>
    </form>
@endcan

@forelse ($tipi as $t)
    @php
        $mio = old('_tipo') === $t->id;
        $scelteMansioni = $mio ? (array) old('mansioni', []) : $t->mansioni->modelKeys();
        $scelteCorsi = $mio ? (array) old('corsi', []) : $t->corsi->modelKeys();
    @endphp
    <details class="card mb-2" @if ($mio) open @endif>
        <summary class="card-header">
            {{ $t->nome }}
            <span class="small text-muted">
                {{ $t->durata_mesi === null ? 'senza scadenza' : ($t->durata_mesi === 1 ? 'vale 1 mese' : "vale {$t->durata_mesi} mesi") }}@if ($t->mansioni->isNotEmpty() || $t->corsi->isNotEmpty()), richiesta per: {{ $t->mansioni->pluck('nome')->merge($t->corsi->pluck('nome'))->implode(', ') }}@endif
            </span>
            @if ($t->riservata)<span class="badge bg-secondary">Riservata</span>@endif
        </summary>
        <div class="card-body">
            @can('update', $t)
                <form method="POST" action="{{ route('abilitazioni.tipi.update', $t) }}" class="row g-2">
                    @csrf @method('PUT')
                    <input type="hidden" name="_tipo" value="{{ $t->id }}">
                    <div class="col-md-5">
                        <label class="form-label" for="nome-{{ $t->id }}">Nome</label>
                        <input type="text" class="form-control" id="nome-{{ $t->id }}" name="nome" value="{{ $mio ? old('nome') : $t->nome }}" maxlength="150" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="durata-{{ $t->id }}">Durata in mesi</label>
                        <input type="number" class="form-control" id="durata-{{ $t->id }}" name="durata_mesi" value="{{ $mio ? old('durata_mesi') : $t->durata_mesi }}" min="1" max="600">
                        <div class="form-text">Vale per quelle che registri da ora.</div>
                    </div>
                    @if ($riservate && $t->abilitazioni_count === 0)
                        <div class="col-md-3 form-check ms-2 align-self-center">
                            <input type="checkbox" class="form-check-input" id="riservata-{{ $t->id }}" name="riservata" value="1" @checked($mio ? old('riservata') : $t->riservata)>
                            <label class="form-check-label" for="riservata-{{ $t->id }}">Riservata</label>
                        </div>
                    @endif
                    @foreach (['mansioni' => ['Mansioni che la richiedono', $mansioni, $scelteMansioni], 'corsi' => ['Corsi che la richiedono all\'istruttore', $corsi, $scelteCorsi]] as $campo => [$titolo, $voci, $scelte])
                        @if ($voci->isNotEmpty())
                            <fieldset class="col-md-6">
                                <legend class="h6">{{ $titolo }}</legend>
                                @foreach ($voci as $voce)
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input" id="{{ $campo }}-{{ $t->id }}-{{ $voce->id }}" name="{{ $campo }}[]" value="{{ $voce->id }}" @checked(in_array($voce->id, $scelte, true))>
                                        <label class="form-check-label" for="{{ $campo }}-{{ $t->id }}-{{ $voce->id }}">{{ $voce->nome }}</label>
                                    </div>
                                @endforeach
                            </fieldset>
                        @endif
                    @endforeach
                    <div class="col-12"><button type="submit" class="btn btn-primary btn-sm">Salva</button></div>
                </form>
            @endcan
            @can('delete', $t)
                @if ($t->abilitazioni_count === 0)
                    <form method="POST" action="{{ route('abilitazioni.tipi.destroy', $t) }}" class="mt-2" data-conferma="Togliere «{{ $t->nome }}» dal catalogo?">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-outline-danger btn-sm">Togli dal catalogo</button>
                    </form>
                @endif
            @endcan
        </div>
    </details>
@empty
    <p class="text-muted">Nessuna abilitazione.</p>
@endforelse
@endsection
