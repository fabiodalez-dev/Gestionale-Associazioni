@extends('pubblico.layouts.app')

@section('title', __('Donazione ricorrente — ').$associazione->nome)

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card shadow-sm"><div class="card-body p-4">
                @if (session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
                @if (session('checkout_error'))<div class="alert alert-danger" role="alert">{{ session('checkout_error') }}</div>@endif
                <h1 class="h4">{{ __('La tua donazione a :nome', ['nome' => $associazione->nome]) }}</h1>
                <p>&euro; {{ number_format((float) $ricorrenza->importo, 2, ',', '.') }}, {{ mb_strtolower(__(\App\Models\DonazioneRicorrente::FREQUENZE[$ricorrenza->frequenza] ?? '')) }}.</p>
                @if ($ricorrenza->stato === \App\Models\DonazioneRicorrente::STATO_TERMINATA)
                    <p class="mb-0">{{ __('Fermata il :data. Grazie per il sostegno.', ['data' => \App\Support\OraItaliana::di($ricorrenza->terminata_il)?->format('d/m/Y')]) }}</p>
                @elseif ($ricorrenza->stato === \App\Models\DonazioneRicorrente::STATO_ATTIVA)
                    <p>{{ __('Grazie! A ogni addebito ricevi la ricevuta per email, con il link a questa pagina.') }}</p>
                    <form method="POST" action="{{ $urlFerma }}">@csrf<button type="submit" class="btn btn-outline-danger">{{ __('Ferma la donazione') }}</button></form>
                @else
                    <p class="mb-0">{{ __('Aspettiamo la conferma del pagamento. Riceverai la ricevuta per email.') }}</p>
                @endif
                @if ($sito !== null)<div class="mt-4">@include('pubblico._torna-al-sito', ['classe' => 'btn-outline-secondary'])</div>@endif
            </div></div>
        </div>
    </div>
@endsection
