@extends('layouts.app')

@section('title', 'Nuova revisione inventario - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-clipboard-plus me-2"></i>Nuova revisione inventario</h1>
            <p class="text-muted mb-0">All'apertura l'elenco delle attrezzature da contare viene congelato</p>
        </div>
        <a href="{{ route('revisioni-inventario.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Revisioni
        </a>
    </div>

    <div class="card" style="max-width: 720px">
        <div class="card-body">
            <form method="POST" action="{{ route('revisioni-inventario.store') }}">
                @csrf
                <div class="mb-3">
                    <label for="revisione_nome" class="form-label">Nome <span class="text-danger">*</span></label>
                    <input type="text" class="form-control @error('nome') is-invalid @enderror" id="revisione_nome" name="nome"
                           value="{{ old('nome', 'Revisione '.\App\Support\OraItaliana::oggi()->format('d/m/Y')) }}" maxlength="150" required>
                    @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                <p class="text-muted small mb-2">Perimetro facoltativo: senza filtri si contano tutte le attrezzature non perse.</p>
                <div class="row">
                    @if ($sedi->isNotEmpty() || $sedeObbligatoria)
                        <div class="col-md-6 mb-3">
                            <label for="revisione_sede" class="form-label">Sede</label>
                            <select class="form-select @error('sede_id') is-invalid @enderror" id="revisione_sede" name="sede_id" @required($sedeObbligatoria)>
                                <option value="">{{ $sedeObbligatoria ? 'Scegli una sede' : 'Tutte le sedi' }}</option>
                                @foreach ($sedi as $sede)
                                    <option value="{{ $sede->id }}" @selected(old('sede_id') === $sede->id)>{{ $sede->nome }}</option>
                                @endforeach
                            </select>
                            @error('sede_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    @endif
                    <div class="col-md-6 mb-3">
                        <label for="revisione_categoria" class="form-label">Categoria</label>
                        <select class="form-select @error('filtro_categoria') is-invalid @enderror" id="revisione_categoria" name="filtro_categoria">
                            <option value="">Tutte le categorie</option>
                            @foreach ($categorie as $cat)
                                <option value="{{ $cat }}" @selected(old('filtro_categoria') === $cat)>{{ $cat }}</option>
                            @endforeach
                        </select>
                        @error('filtro_categoria')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6 mb-3">
                        <label for="revisione_spazio" class="form-label">Spazio</label>
                        <select class="form-select @error('filtro_spazio_id') is-invalid @enderror" id="revisione_spazio" name="filtro_spazio_id">
                            <option value="">Tutti gli spazi</option>
                            @foreach ($spazi as $sp)
                                <option value="{{ $sp->id }}" @selected(old('filtro_spazio_id') === $sp->id)>{{ $sp->nome }}</option>
                            @endforeach
                        </select>
                        @error('filtro_spazio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6 mb-3">
                        <label for="revisione_ubicazione" class="form-label">Ubicazione (contiene)</label>
                        <input type="text" class="form-control @error('filtro_ubicazione') is-invalid @enderror" id="revisione_ubicazione"
                               name="filtro_ubicazione" value="{{ old('filtro_ubicazione') }}" maxlength="200" placeholder="Es. Magazzino">
                        @error('filtro_ubicazione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>

                <button type="submit" class="btn btn-primary"><i class="bi bi-play-fill me-1"></i>Apri revisione</button>
            </form>
        </div>
    </div>
@endsection
