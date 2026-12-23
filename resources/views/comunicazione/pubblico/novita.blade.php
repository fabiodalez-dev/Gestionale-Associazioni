@extends('pubblico.layouts.app')

@section('title', __('Novità — ').$associazione->nome)

{{-- Canonical: ?page=N solo dalla seconda pagina in poi --}}
@section('canonical', $annunci->currentPage() > 1 ? route('pubblico.novita', ['associazione' => $associazione->slug, 'page' => $annunci->currentPage()]) : route('pubblico.novita', $associazione->slug))

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Novità'), 'url' => route('pubblico.novita', $associazione->slug)],
    ]])

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><i class="bi bi-megaphone me-2"></i>{{ __('Novità') }}</h1>
        <a href="{{ route('pubblico.home.show', $associazione->slug) }}" class="small">{{ __('Torna alla home') }}</a>
    </div>

    @if ($annunci->isEmpty())
        <div class="text-center text-muted py-5">
            <i class="bi bi-megaphone display-5 d-block mb-2"></i>
            {{ __('Nessuna novità al momento. Torna a trovarci presto!') }}
        </div>
    @else
        @foreach ($annunci as $annuncio)
            @include('comunicazione._annuncio-card', ['annuncio' => $annuncio])
        @endforeach

        <div class="d-flex justify-content-center mt-3">
            {{ $annunci->links() }}
        </div>
    @endif
@endsection
