@extends('pubblico.layouts.app')

@section('title', __('Richiedi modifica dati — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-4">{{ __('Richiedi modifica dati') }}</h1>

    @include('pubblico.account._nav')
    @if ($tutela)
        @include('pubblico.account._tutela-nav')
    @endif

    <p class="text-muted">
        {{ __('Proponi modifiche ai dati anagrafici della scheda socio (') }}<strong>{{ $socio->nome_completo }}</strong>, {{ __('n. :numero_socio): verranno applicate dopo l\'approvazione dell\'associazione. Compila solo i campi da cambiare.', ['numero_socio' => $socio->numero_socio]) }}
    </p>

    @if ($richiestaPendente !== null)
        <div class="alert alert-info">
            <i class="bi bi-hourglass-split me-1"></i>
            {{ __('C\'è una richiesta inviata il') }} <strong>{{ \App\Support\OraItaliana::di($richiestaPendente->created_at)?->format('d/m/Y H:i') }}</strong>
            {{ __('in attesa di approvazione. Potrai inviarne un\'altra quando sarà stata gestita.') }}
        </div>
    @else
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="bi bi-pencil-square me-1"></i>{{ __('Nuova richiesta') }}</div>
            <div class="card-body">
                <form method="POST" action="{{ $tutela ? route('pubblico.account.tutele.modifica-dati.store', [$associazione->slug, $tutela]) : route('pubblico.account.modifica-dati.store', $associazione->slug) }}">
                    @csrf
                    @include('membri.partials.form-modifica-dati', ['socio' => $socio, 'service' => $service, 'indirizziUrl' => url('a/'.$associazione->slug.'/indirizzi')])
                    <div class="mt-4">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-send me-1"></i>{{ __('Invia richiesta') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @include('membri.partials.storico-richieste-modifica', ['richieste' => $richieste, 'service' => $service])
    @include('membri._link-recesso')
@endsection
