@extends('membri.pagina')

@section('title', __('Lascio l\'associazione'))

@section('pagina')
@if ($impostazioni->testo)
    <div class="card mb-4"><div class="card-body text-break">
        {!! nl2br(e($impostazioni->testo)) !!}
        @if ($impostazioni->regola_data) <h2 class="h6 mt-3">{{ __('Da quando ha effetto') }}</h2>{!! nl2br(e($impostazioni->regola_data)) !!} @endif
    </div></div>
@endif

@if ($aperta)
    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">{{ __('Richiesta in attesa') }}</h2>
        <p>{{ __('Inviata il :data. L\'iscrizione resta com\'è finché la segreteria non registra l\'uscita.', ['data' => $aperta->confermata_at->timezone('Europe/Rome')->format('d/m/Y')]) }}</p>
        @if ($mia && $aperta->motivo) <p class="text-muted text-break">{!! nl2br(e($aperta->motivo)) !!}</p> @endif
        @if ($puoRitirare)
            <form method="POST" action="{{ $pagina->rotta('recesso.ritira') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-primary">{{ __('Ritira la richiesta') }}</button>
            </form>
        @else
            <p class="mb-0">{{ __('La può ritirare chi l\'ha inviata.') }}</p>
        @endif
    </div></div>
@elseif (! $puoConfermare)
    <p>{{ __('Per un minorenne la richiesta la fa chi ne ha la tutela, dal suo account.') }}</p>
@else
    <div class="card mb-4"><div class="card-body">
        <p>{{ __('La richiesta arriva alla segreteria, che registra l\'uscita e ti avvisa per email. Fino ad allora puoi ritirarla.') }}</p>
        <form method="POST" action="{{ $pagina->rotta('recesso.store') }}">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="motivo">{{ __('Motivo (facoltativo)') }}</label>
                <textarea class="form-control" id="motivo" name="motivo" rows="3" maxlength="2000">{{ old('motivo') }}</textarea>
            </div>
            @if ($conPassword)
                <div class="mb-3">
                    <label class="form-label" for="password">{{ __('La tua password') }}</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror" id="password" name="password" autocomplete="current-password" required>
                    @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            @elseif ($errors->has('password'))
                <div class="alert alert-danger">{{ $errors->first('password') }}</div>
            @endif
            @if (! $conPassword && ! $conEmail) <p class="mb-0">{{ __('Per confermare serve un indirizzo email che funziona: scrivi alla segreteria.') }}</p> @endif
            <div class="d-flex flex-wrap gap-2">
                @if ($conPassword) <button type="submit" name="conferma" value="password" class="btn btn-danger">{{ __('Chiedi di lasciare l\'associazione') }}</button> @endif
                @if ($conEmail) <button type="submit" name="conferma" value="link" class="btn btn-outline-danger" formnovalidate>{{ __('Conferma con un link via email') }}</button> @endif
            </div>
        </form>
    </div></div>
@endif
@endsection
