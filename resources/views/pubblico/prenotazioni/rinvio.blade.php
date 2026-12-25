@extends('pubblico.layouts.app')

@section('title', __('Nuova data').' — '.$evento->titolo)

@section('content')
@php use App\Models\Prenotazione; @endphp
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <h1 class="h3">{{ $evento->titolo }}</h1>
        <p class="text-muted">{{ __('Prenotazione :codice', ['codice' => $prenotazione->codice]) }}, {{ $prenotazione->posti }} {{ $prenotazione->posti === 1 ? __('posto') : __('posti') }}</p>

        @if ($evento->isAnnullato())
            <div class="alert alert-danger">{{ __('L\'evento è stato annullato.') }} {{ $evento->avviso_cambio }}</div>
        @else
            <dl class="mb-3">
                <dt>{{ __('Data di prima') }}</dt><dd><s>{{ $evento->rinviato_dal?->format('d/m/Y H:i') }}</s></dd>
                <dt>{{ __('Nuova data') }}</dt><dd class="fs-5">{{ $evento->data_evento->format('d/m/Y H:i') }}</dd>
            </dl>
            @if (filled($evento->avviso_cambio))<p>{{ $evento->avviso_cambio }}</p>@endif
        @endif

        @if ($prenotazione->rinvio_risposta === Prenotazione::RINVIO_RINUNCIA)
            <div class="alert alert-secondary">{{ __('Hai rinunciato: la prenotazione è annullata.') }}@if ($prenotazione->versato() > 0) {{ __('L\'associazione ti restituirà ciò che hai pagato.') }}@endif</div>
        @elseif ($aperto)
            @if ($prenotazione->rinvio_risposta === Prenotazione::RINVIO_CONFERMA)
                <div class="alert alert-success">{{ __('Hai confermato: ti aspettiamo alla nuova data.') }}</div>
            @endif
            <p>{{ __('Puoi rispondere fino al :data. Se non rispondi, la prenotazione resta valida per la nuova data.', ['data' => $evento->rinvio_entro->format('d/m/Y')]) }}</p>
            <div class="d-grid gap-2">
                @if ($prenotazione->rinvio_risposta !== Prenotazione::RINVIO_CONFERMA)
                    <form method="POST" action="{{ $urlInvio }}">@csrf<input type="hidden" name="risposta" value="{{ Prenotazione::RINVIO_CONFERMA }}"><button type="submit" class="btn btn-primary btn-lg w-100">{{ __('Confermo, ci sarò') }}</button></form>
                @endif
                <form method="POST" action="{{ $urlInvio }}" data-conferma="{{ __('Vuoi rinunciare? La prenotazione viene annullata.') }}">@csrf<input type="hidden" name="risposta" value="{{ Prenotazione::RINVIO_RINUNCIA }}"><button type="submit" class="btn btn-outline-danger btn-lg w-100">{{ __('Rinuncio') }}</button></form>
            </div>
            @if ($prenotazione->versato() > 0)
                <p class="text-muted mt-3">{{ __('Se rinunci, l\'associazione ti restituirà ciò che hai pagato: € :importo.', ['importo' => number_format($prenotazione->versato(), 2, ',', '.')]) }}</p>
            @endif
        @elseif (! $evento->isAnnullato())
            <div class="alert alert-secondary">{{ __('Il tempo per rispondere al rinvio è passato, o la prenotazione non è più attiva.') }}</div>
        @endif
    </div>
</div>
@endsection
