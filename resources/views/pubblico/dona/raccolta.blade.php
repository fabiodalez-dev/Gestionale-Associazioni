@extends('pubblico.layouts.app')

@php
    $euro = fn (float $v): string => '€ '.number_format($v, fmod($v, 1.0) === 0.0 ? 0 : 2, ',', '.');
    $obiettivo = (float) $raccolta->obiettivo;
    $parte = $obiettivo > 0 ? (int) floor($raccolto * 100 / $obiettivo) : null;
    $foto = $raccolta->hasMedia(\App\Models\RaccoltaFondi::COLLEZIONE_FOTO) ? route('pubblico.raccolte.foto', [$associazione->slug, $raccolta->id]) : null;
@endphp

@section('title', $raccolta->nome.' — '.$associazione->nome)
@section('og_description', \Illuminate\Support\Str::limit((string) $raccolta->testo, 160))
@if ($foto !== null)
    @section('og_image', $foto)
@endif

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Sostienici'), 'url' => route('pubblico.dona.show', $associazione->slug)],
        ['nome' => $raccolta->nome, 'url' => route('pubblico.raccolte.show', [$associazione->slug, $raccolta->id])],
    ]])

    <div class="row justify-content-center">
        <div class="col-lg-7">
            <h1 class="h3 fw-bold mb-3">{{ $raccolta->nome }}</h1>
            @if ($foto !== null)<img src="{{ $foto }}" alt="" class="img-fluid rounded mb-3 w-100">@endif
            <p style="white-space: pre-line; overflow-wrap: anywhere">{{ $raccolta->testo }}</p>

            <div class="card mb-4">
                <div class="card-body">
                    <p class="mb-2"><strong class="fs-4">{{ $euro($raccolto) }}</strong> {{ $parte !== null ? __('raccolti su :obiettivo', ['obiettivo' => $euro($obiettivo)]) : __('raccolti finora') }}@if ($parte !== null) ({{ $parte }}%)@endif</p>
                    @if ($parte !== null)
                        <div class="progress mb-2" role="progressbar" aria-label="{{ __('Quanto è stato raccolto') }}" aria-valuenow="{{ min($parte, 100) }}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: {{ min($parte, 100) }}%"></div></div>
                    @endif
                    <p class="text-muted small mb-0">
                        @if ($raccolta->aperta()) {{ __('Si può donare fino al :data.', ['data' => $raccolta->al->format('d/m/Y')]) }}
                        @elseif ($raccolta->dal->toDateString() > \App\Support\OraItaliana::adesso()->toDateString()) {{ __('Si può donare dal :data.', ['data' => $raccolta->dal->format('d/m/Y')]) }}
                        @else {{ __('Raccolta chiusa il :data. Grazie a chi ha partecipato.', ['data' => $raccolta->al->format('d/m/Y')]) }} @endif
                    </p>
                </div>
            </div>

            @if ($raccolta->aperta() && \App\Support\PaginaIncorporata::origine(request()) !== null)
                {{-- In un altro sito né la sessione né i pagamenti funzionano: si dona a pagina intera --}}
                @if ($hasStripe || $hasPayPal || $hasSatispay)
                    <a href="{{ route('pubblico.raccolte.show', ['associazione' => $associazione->slug, 'raccolta' => $raccolta->id] + \App\Support\PaginaIncorporata::versoIntera(request(), $associazione)) }}" class="btn btn-primary btn-lg">{{ __('Dona ora') }}</a>
                @endif
            @elseif ($raccolta->aperta())
                @include('pubblico.dona._modulo')
            @elseif (session('checkout_error'))
                <div class="alert alert-danger" role="alert">{{ session('checkout_error') }}</div>
            @endif
        </div>
    </div>
@endsection
