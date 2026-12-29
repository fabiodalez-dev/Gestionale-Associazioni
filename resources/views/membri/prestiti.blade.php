@extends('membri.pagina')

@section('title', __('Prestiti'))

@section('pagina')
@error('prestito')<div class="alert alert-warning">{{ $message }}</div>@enderror

@if ($inCasa->isNotEmpty())
    <h2 class="h5">{{ __('Hai in prestito') }}</h2>
    <div class="list-group mb-4">
        @foreach ($inCasa as ['prestito' => $p, 'fermo' => $fermo])
            <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><strong>{{ $p->attrezzatura?->nome }}</strong>{{ $p->quantita > 1 ? ' × '.$p->quantita : '' }}<br>
                    <span class="{{ $p->isInRitardo() ? 'text-danger' : 'text-muted' }}">{{ __('Da riportare entro il :data', ['data' => $p->restituzione_prevista->format('d/m/Y')]) }}</span></span>
                @if ($fermo === null)
                    <form method="POST" action="{{ $pagina->rotta('prestiti.proroga', $p) }}">@csrf<button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Tienilo altri :giorni giorni', ['giorni' => $impostazioni->giorni]) }}</button></form>
                @else
                    <span class="text-muted small">{{ $fermo }}</span>
                @endif
            </div>
        @endforeach
    </div>
@endif

@if ($richieste->isNotEmpty())
    <h2 class="h5">{{ __('Hai chiesto') }}</h2>
    <div class="list-group mb-4">
        @foreach ($richieste as $r)
            @php($mia = $pagina->scrittaDaMe($r->account_id, $r->da_tutore))
            <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="text-break"><strong>{{ $r->attrezzatura?->nome }}</strong><br>
                    {{ __(match ($r->stato) { 'approvata' => 'Pronto: puoi ritirarlo', 'rifiutata' => 'Non accolta', default => 'In attesa' }) }}{{ $mia && $r->risposta ? ' · '.$r->risposta : '' }}</span>
                @if ($mia && $r->stato !== 'rifiutata')
                    <form method="POST" action="{{ $pagina->rotta('prestiti.rinuncia', $r) }}" data-conferma="{{ __('Annullare la richiesta?') }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('Non mi serve più') }}</button></form>
                @endif
            </div>
        @endforeach
    </div>
@endif

@if ($impostazioni->attivi)
    <h2 class="h5">{{ __('Che cosa si può chiedere') }}</h2>
    <form method="GET" action="{{ $pagina->rotta('prestiti') }}" class="row g-2 mb-3">
        <div class="col-sm-5"><input type="search" class="form-control" name="cerca" maxlength="100" value="{{ is_string(request('cerca')) ? request('cerca') : '' }}" placeholder="{{ __('Cerca') }}" aria-label="{{ __('Cerca') }}"></div>
        @if ($categorie->count() > 1)
            <div class="col-sm-4"><select class="form-select" name="categoria" aria-label="{{ __('Categoria') }}"><option value="">{{ __('Tutte le categorie') }}</option>@foreach ($categorie as $c)<option value="{{ $c }}" @selected(request('categoria') === $c)>{{ $c }}</option>@endforeach</select></div>
        @endif
        <div class="col-sm-auto"><button type="submit" class="btn btn-outline-primary">{{ __('Cerca') }}</button></div>
    </form>
    @if ($beni->isEmpty())
        <p class="text-muted">{{ __('Non c\'è niente con questa ricerca.') }}</p>
    @endif
    <div class="row g-3">
        @foreach ($beni as ['bene' => $b, 'liberi' => $liberi, 'coda' => $coda])
            <div class="col-md-6 col-xl-4">
                <div class="card h-100">
                    @if ($b->getFirstMedia(\App\Models\Attrezzatura::COLLEZIONE_FOTO))<img src="{{ $pagina->rotta('prestiti.foto', $b) }}" alt="" loading="lazy" class="card-img-top" style="height: 11rem; object-fit: cover">@endif
                    <div class="card-body d-flex flex-column">
                        <h3 class="h6 text-break">{{ $b->nome }}</h3>
                        <p class="small text-muted mb-2">{{ $b->categoria }}{{ $b->spazio ? ' · '.$b->spazio->nome : '' }}</p>
                        @if ($b->descrizione)<p class="small text-break">{{ \Illuminate\Support\Str::limit($b->descrizione, 200) }}</p>@endif
                        <p class="small mt-auto mb-2">
                            @if ($liberi > $coda) <span class="text-success">{{ __('Disponibile') }}</span>
                            @else {{ __('Non disponibile adesso') }}{{ $coda > 0 ? ' · '.__('in coda: :numero', ['numero' => $coda]) : '' }} @endif
                        </p>
                        @if ($occupati->contains($b->id))
                            <span class="small text-muted">{{ __('Lo hai già in prestito o lo hai già chiesto.') }}</span>
                        @else
                            <form method="POST" action="{{ $pagina->rotta('prestiti.store') }}">
                                @csrf
                                <input type="hidden" name="bene" value="{{ $b->id }}">
                                <input type="text" class="form-control form-control-sm mb-2" name="nota" maxlength="500" placeholder="{{ __('Quando ti serve (facoltativo)') }}" aria-label="{{ __('Quando ti serve (facoltativo)') }}">
                                <button type="submit" class="btn btn-sm btn-primary">{{ $liberi > $coda ? __('Chiedi in prestito') : __('Mettiti in coda') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
    <div class="mt-3">{{ $beni->links('pagination::bootstrap-5') }}</div>
@endif
@endsection
