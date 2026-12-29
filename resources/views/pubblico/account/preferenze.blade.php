@extends('pubblico.layouts.app')

@section('title', __('Preferenze — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-4">{{ __('Preferenze') }}</h1>

    @include('pubblico.account._nav')

    <div class="card" style="max-width: 640px;">
        <div class="card-header fw-semibold"><i class="bi bi-toggles me-1"></i>{{ __('Comunicazioni') }}</div>
        <div class="card-body">
            <form method="POST" action="{{ route('pubblico.account.preferenze.aggiorna', $associazione->slug) }}">
                @csrf
                @method('PATCH')

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="newsletter"
                           name="newsletter" value="1" @checked($preferenze['newsletter'])>
                    <label class="form-check-label" for="newsletter">
                        {{ __('Newsletter') }}
                        <span class="text-muted small d-block">{{ __('Novità e aggiornamenti di :nome.', ['nome' => $associazione->nome]) }}</span>
                    </label>
                </div>

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="promemoria_eventi"
                           name="promemoria_eventi" value="1" @checked($preferenze['promemoria_eventi'])>
                    <label class="form-check-label" for="promemoria_eventi">
                        {{ __('Promemoria eventi') }}
                        <span class="text-muted small d-block">{{ __('Email di promemoria 24 ore prima degli eventi prenotati.') }}</span>
                    </label>
                </div>

                <div class="form-check form-switch mb-4">
                    <input class="form-check-input" type="checkbox" role="switch" id="marketing"
                           name="marketing" value="1" @checked($preferenze['marketing'])>
                    <label class="form-check-label" for="marketing">
                        {{ __('Comunicazioni promozionali') }}
                        <span class="text-muted small d-block">{{ __('Promozioni e iniziative dei partner dell\'associazione.') }}</span>
                    </label>
                </div>

                @if ($lingue !== [])
                    <div class="mb-4">
                        <label class="form-label" for="lingua">{{ __('Lingua delle email') }}</label>
                        <select class="form-select @error('lingua') is-invalid @enderror" id="lingua" name="lingua">
                            @foreach ($lingue as $sigla => $nome)
                                <option value="{{ $sigla }}" lang="{{ $sigla }}" @selected(old('lingua', $account->preferredLocale()) === $sigla)>{{ $nome }}</option>
                            @endforeach
                        </select>
                        @error('lingua')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ __('Vale per le email automatiche: benvenuto, quote, ricevute, tessera, prenotazioni. Gli altri messaggi restano nella lingua in cui li scrive l\'associazione.') }}</div>
                    </div>
                @endif

                <button type="submit" class="btn btn-primary">{{ __('Salva preferenze') }}</button>
            </form>
        </div>
    </div>
@endsection
