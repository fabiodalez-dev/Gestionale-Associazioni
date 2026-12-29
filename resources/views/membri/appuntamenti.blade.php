@extends('membri.pagina')

@section('title', __('Appuntamenti con la segreteria'))

@section('pagina')
@error('appuntamento')<div class="alert alert-warning">{{ $message }}</div>@enderror

@if ($presi->isNotEmpty())
    <h2 class="h5">{{ __('I tuoi appuntamenti') }}</h2>
    <div class="list-group mb-4">
        @foreach ($presi as $a)
            <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="text-break"><strong>{{ $a->quando() }}</strong>@if ($a->sede)<br>{{ $a->sede->nome }}@endif @if ($a->motivo)<br><span class="text-muted">{{ $a->motivo }}</span>@endif</span>
                <span class="d-flex flex-wrap gap-2">
                    <a href="{{ $pagina->rotta('appuntamenti.calendario', $a) }}" class="btn btn-sm btn-outline-secondary">{{ __('Metti in calendario') }}</a>
                    <form method="POST" action="{{ $pagina->rotta('appuntamenti.disdici', $a) }}" data-conferma="{{ __('Disdire l\'appuntamento?') }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Disdici') }}</button></form>
                </span>
            </div>
        @endforeach
    </div>
@endif

@if ($impostazioni->attivi)
    @if ($impostazioni->istruzioni)<p style="white-space: pre-line">{{ $impostazioni->istruzioni }}</p>@endif
    @if ($posti === null)
        <p class="text-muted">{{ __('Per prenderne un altro disdici prima quello che hai.') }}</p>
    @elseif ($posti->isEmpty())
        <p class="text-muted">{{ __('Non ci sono orari liberi nei prossimi giorni.') }}</p>
    @else
        <form method="POST" action="{{ $pagina->rotta('appuntamenti.store') }}" class="card"><div class="card-body">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="posto">{{ __('Giorno e ora') }}</label>
                <select class="form-select @error('posto') is-invalid @enderror" id="posto" name="posto" required>
                    <option value="">{{ __('Scegli') }}</option>
                    @foreach ($posti as $delGiorno)
                        <optgroup label="{{ $delGiorno[0]['inizio']->locale(app()->getLocale())->isoFormat('dddd D MMMM') }}">
                            @foreach ($delGiorno as $p)
                                <option value="{{ $p['fascia']->id.' '.$p['inizio']->format('Y-m-d H:i') }}" @selected(old('posto') === $p['fascia']->id.' '.$p['inizio']->format('Y-m-d H:i'))>{{ $p['inizio']->format('H:i') }}{{ $p['fascia']->sede ? ' · '.$p['fascia']->sede->nome : '' }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('posto')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3">
                <label class="form-label" for="motivo">{{ __('Di che cosa hai bisogno (facoltativo)') }}</label>
                <input type="text" class="form-control @error('motivo') is-invalid @enderror" id="motivo" name="motivo" maxlength="500" value="{{ old('motivo') }}">
                @error('motivo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Prendi l\'appuntamento') }}</button>
        </div></form>
    @endif
@endif
@endsection
