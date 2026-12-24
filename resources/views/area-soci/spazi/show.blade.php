@extends('area-soci.layouts.app')

@section('title', $spazio->nome.' - Area Riservata')

@section('content')
    @php
        $tariffa = (float) $spazio->soci_tariffa;
        $libere = collect($giorni)->sum(fn ($g) => collect($g['fasce'])->where('libera', true)->count());
    @endphp
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.spazi') }}"><i class="bi bi-arrow-left me-1"></i>Spazi</a>
        <h1 class="h2">{{ $spazio->nome }}</h1>
    </div>
    @if ($spazio->descrizione)<p>{!! nl2br(e($spazio->descrizione)) !!}</p>@endif
    <p class="small text-muted">
        {{ $tariffa > 0 ? '€ '.number_format($tariffa, 2, ',', '.').' a prenotazione.' : 'Gratuito.' }}
        @if ($spazio->soci_max_settimana)Al massimo {{ $spazio->soci_max_settimana }} a settimana.@endif
        @if ($spazio->soci_approvazione)L'associazione valuta ogni richiesta.@endif
        @if ($tariffa > 0 && $spazio->soci_ore_pagamento)Se non paghi entro {{ $spazio->soci_ore_pagamento }} ore l'orario torna libero.@endif
        Puoi annullare fino a {{ $spazio->soci_ore_annullo }} ore prima.
    </p>
    @error('inizio')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror

    <nav class="d-flex justify-content-between mb-3" aria-label="Settimane">
        @if ($prima)<a class="btn btn-outline-secondary btn-sm" href="{{ route('area-soci.spazi.show', [$spazio->id, 'settimana' => $prima]) }}"><i class="bi bi-chevron-left"></i> Settimana prima</a>@else<span></span>@endif
        @if ($dopo)<a class="btn btn-outline-secondary btn-sm" href="{{ route('area-soci.spazi.show', [$spazio->id, 'settimana' => $dopo]) }}">Settimana dopo <i class="bi bi-chevron-right"></i></a>@endif
    </nav>

    <form method="POST" action="{{ route('area-soci.spazi.prenota', $spazio->id) }}">
        @csrf
        @foreach ($giorni as $data => $giorno)
            @continue($giorno['chiuso'] === null && $giorno['fasce'] === [])
            <fieldset class="mb-3">
                <legend class="fs-6 fw-semibold">{{ ucfirst(\Illuminate\Support\Carbon::parse($data)->locale('it')->isoFormat('dddd D MMMM')) }}</legend>
                @if ($giorno['chiuso'] !== null)
                    <span class="text-muted small">Chiuso: {{ $giorno['chiuso'] }}</span>
                @else
                    <div class="d-flex flex-wrap gap-2">
                        @foreach ($giorno['fasce'] as $fascia)
                            @php $valore = $fascia['dal']->format('Y-m-d H:i'); $id = 'f'.$fascia['dal']->format('YmdHi'); @endphp
                            <input type="radio" class="btn-check" name="inizio" id="{{ $id }}" value="{{ $valore }}" required @disabled(! $fascia['libera'] || ! $attivo) @checked(old('inizio') === $valore && $fascia['libera'])>
                            <label class="btn btn-sm {{ $fascia['libera'] ? 'btn-outline-primary' : 'btn-outline-secondary' }}" for="{{ $id }}">{{ $fascia['dal']->format('H:i') }}–{{ $fascia['al']->format('H:i') }}@unless ($fascia['libera'])<span class="visually-hidden"> non disponibile</span>@endunless</label>
                        @endforeach
                    </div>
                @endif
            </fieldset>
        @endforeach
        @if (! $attivo)
            <p class="text-muted">Per prenotare serve un'iscrizione attiva: scrivi alla segreteria.</p>
        @elseif ($libere === 0)
            <p class="text-muted">In questa settimana non ci sono orari liberi.</p>
        @else
            <button type="submit" class="btn btn-primary">{{ $spazio->soci_approvazione ? 'Invia la richiesta' : 'Prenota' }}</button>
        @endif
    </form>
@endsection
