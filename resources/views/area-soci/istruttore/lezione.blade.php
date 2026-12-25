@extends('area-soci.layouts.app')

@section('title', 'Appello - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.lezioni') }}"><i class="bi bi-arrow-left me-1"></i>I miei corsi</a>
        <h1 class="h2">{{ $lezione->corso->nome ?? $lezione->titolo }} @include('eventi._badge-cambio', ['evento' => $lezione])</h1>
        <p class="text-muted mb-0">{{ $lezione->data_evento->translatedFormat('l d F, H:i') }}{{ $lezione->luogo ? ' · '.$lezione->luogo : '' }}</p>
    </div>

    @if (session('rifiuti'))
        <div class="alert alert-warning" role="alert">
            <p class="mb-1">Non segnati:</p>
            <ul class="mb-0">@foreach (session('rifiuti') as $riga)<li>{{ $riga }}</li>@endforeach</ul>
        </div>
    @endif
    @error('presenti')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror

    @if ($soci->isEmpty())
        <p class="text-muted">Nessun iscritto per questa lezione.</p>
    @else
        <form method="POST" action="{{ route('area-soci.lezioni.appello', $lezione) }}">
            @csrf
            <p class="text-muted small">{{ $presenti->count() }} presenti su {{ $soci->count() }}. {{ $aperto ? 'Una presenza salvata si toglie solo dalla segreteria.' : 'L\'appello non è aperto.' }}</p>
            <ul class="list-group mb-3">
                @foreach ($soci as $socio)
                    <li class="list-group-item d-flex align-items-center gap-3">
                        <input class="form-check-input flex-shrink-0 fs-4 mt-0" type="checkbox" id="s-{{ $socio->id }}" name="presenti[]" value="{{ $socio->id }}" @checked($presenti->has($socio->id)) @disabled(! $aperto || $presenti->has($socio->id))>
                        @if ($socio->fotoPercorso())
                            <img src="{{ route('area-soci.lezioni.foto', [$lezione, $socio->id]) }}" alt="" width="40" height="40" class="rounded-circle object-fit-cover flex-shrink-0" loading="lazy">
                        @endif
                        <div class="flex-grow-1">
                            <label class="fw-semibold d-block" for="s-{{ $socio->id }}">{{ $socio->cognome }} {{ $socio->nome }}</label>
                            @if ($daScalare->has($socio->id))<span class="badge text-bg-info">Confermato, ingresso da scalare</span>@endif
                            @foreach ($avvisi[$socio->id] as $avviso)
                                <span class="badge text-bg-warning">{{ $avviso }}</span>
                            @endforeach
                            @if ($schedeMinori && $socio->isMinorenne())
                                <a class="btn btn-outline-secondary btn-sm my-1" href="{{ route('area-soci.lezioni.minore', [$lezione, $socio->id]) }}">Scheda e ritiro</a>
                            @endif
                            @if ($socio->isMinorenne() && $socio->hasTutore())
                                <div class="small text-muted">{{ $socio->tutore_nome }}@if ($socio->tutore_telefono) · <a href="tel:{{ preg_replace('/[^0-9+]/', '', $socio->tutore_telefono) }}">{{ $socio->tutore_telefono }}</a>@endif</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($aperto)
                <button type="submit" class="btn btn-primary w-100">Salva l'appello</button>
            @endif
        </form>
    @endif
@endsection
