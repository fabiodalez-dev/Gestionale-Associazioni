@extends('layouts.app')

@section('title', 'Formazione e abilitazioni - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-patch-check me-2"></i>Formazione e abilitazioni</h1>
        <p class="text-muted mb-0">Volontari e istruttori: cosa hanno, quando scade e cosa manca per le loro mansioni e i loro corsi.</p>
    </div>
    @can('viewAny', \App\Models\TipoAbilitazione::class)
        <a href="{{ route('abilitazioni.tipi') }}" class="btn btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Catalogo e requisiti</a>
    @endcan
</div>

@if ($tipi->isEmpty())
    <p class="text-muted">Il catalogo è vuoto. @can('create', \App\Models\TipoAbilitazione::class)<a href="{{ route('abilitazioni.tipi') }}">Aggiungi le prime abilitazioni</a>.@endcan</p>
@else
    <form method="GET" action="{{ route('abilitazioni.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-md-4">
            <label class="form-label" for="cerca">Nome</label>
            <input type="search" class="form-control" id="cerca" name="cerca" value="{{ $cerca }}">
        </div>
        <div class="col-md-4">
            <label class="form-label" for="tipo">Chi ha</label>
            <select class="form-select" id="tipo" name="tipo">
                <option value="">Tutti</option>
                @foreach ($tipi as $t)<option value="{{ $t->id }}" @selected($tipo === $t->id)>{{ $t->nome }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-2 form-check ms-2 mb-2">
            <input type="checkbox" class="form-check-input" id="da_sistemare" name="da_sistemare" value="1" @checked($daSistemare)>
            <label class="form-check-label" for="da_sistemare">Solo da sistemare</label>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Filtra</button></div>
    </form>

    @if ($righe->isEmpty())
        <p class="text-muted">Nessuna persona.</p>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Persona</th><th>Da sistemare</th>@foreach ($tipi as $t)<th>{{ $t->nome }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($righe as $riga)
                        <tr>
                            <td><a href="{{ $riga['url'] }}">{{ $riga['persona']->cognome }} {{ $riga['persona']->nome }}</a></td>
                            <td>{{ $riga['mancano'] === [] ? '' : 'Manca: '.implode(', ', $riga['mancano']) }}</td>
                            @foreach ($tipi as $t)
                                @php $a = $riga['valide'][$t->id] ?? null; @endphp
                                <td>{{ $a === null ? '—' : ($a->scade_il?->format('d/m/Y') ?? 'Sì') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="small text-muted">La data è quella di scadenza; «Sì» vuol dire senza scadenza. Quelle scadute non contano.</p>
        {{ $righe->links() }}
    @endif
@endif
@endsection
