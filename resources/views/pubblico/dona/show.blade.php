@extends('pubblico.layouts.app')

@section('title', __('Sostienici — ').$associazione->nome)

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Sostienici'), 'url' => route('pubblico.dona.show', $associazione->slug)],
    ]])

    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="text-center mb-4">
                <h1 class="h3 fw-bold"><i class="bi bi-heart-fill text-danger me-2"></i>{{ __('Sostieni :nome', ['nome' => $associazione->nome]) }}</h1>
                <p class="text-muted">
                    {{ __('Ogni contributo, anche piccolo, ci aiuta a portare avanti le nostre attività. Riceverai la ricevuta della donazione via email.') }}
                </p>
            </div>

            @if ($raccolte->isNotEmpty())
                <div class="mb-4">
                    <h2 class="h5">{{ __('Raccolte fondi in corso') }}</h2>
                    <div class="list-group">
                        @foreach ($raccolte as $r)
                            <a href="{{ route('pubblico.raccolte.show', array_filter(['associazione' => $associazione->slug, 'raccolta' => $r->id, 'ritorno' => $ritorno])) }}" class="list-group-item list-group-item-action d-flex justify-content-between gap-3"><span>{{ $r->nome }}</span><span class="text-muted small text-nowrap">{{ __('fino al :data', ['data' => $r->al->format('d/m/Y')]) }}</span></a>
                        @endforeach
                    </div>
                </div>
            @endif

            @include('pubblico.dona._modulo')
        </div>
    </div>
@endsection
