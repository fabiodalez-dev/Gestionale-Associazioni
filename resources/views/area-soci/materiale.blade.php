@extends('area-soci.layouts.app')

@section('title', 'Divise e materiale - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2">Divise e materiale</h1></div>
    @forelse ($consegne as $c)
        <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div><strong>{{ $c->articolo?->nome }}</strong>@if ($c->quantita > 1), {{ $c->quantita }} pezzi @endif
                <div class="small text-muted">@if ($c->reso_il)Reso il {{ $c->reso_il->format('d/m/Y') }}@elseif ($c->consegnato_il)Consegnato il {{ $c->consegnato_il->format('d/m/Y') }}{{ $c->taglia ? ', taglia '.$c->taglia : '' }}{{ $c->articolo?->da_restituire ? ', da restituire' : '' }}@else Da ritirare @endif</div></div>
            @if (! $c->consegnato_il && $c->articolo?->nomiTaglie())
                <form method="POST" action="{{ route('area-soci.materiale.taglia', $c->id) }}" class="d-flex gap-2">@csrf @method('PUT')<label class="visually-hidden" for="t{{ $c->id }}">Taglia</label><select class="form-select" id="t{{ $c->id }}" name="taglia" required><option value="">Taglia</option>@foreach ($c->articolo->nomiTaglie() as $taglia)<option @selected($c->taglia === $taglia)>{{ $taglia }}</option>@endforeach</select><button type="submit" class="btn btn-primary">Salva</button></form>
            @endif
        </div></div>
    @empty
        <p class="text-muted">Nessun materiale assegnato.</p>
    @endforelse
@endsection
