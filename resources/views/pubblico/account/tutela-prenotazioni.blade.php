@extends('pubblico.layouts.app')

@section('title', __('Prenotazioni di ').$socio->nome_completo)

@section('content')
    <h1 class="h3 mb-4">{{ __('Prenotazioni di :nome_completo', ['nome_completo' => $socio->nome_completo]) }}</h1>
    @include('pubblico.account._nav')
    @include('pubblico.account._tutela-nav')

    <ul class="list-group mb-3">
        @forelse ($prenotazioni as $prenotazione)
            <li class="list-group-item">
                <a href="{{ route('pubblico.account.prenotazioni.show', [$associazione->slug, $prenotazione]) }}">
                    {{ $prenotazione->evento?->titolo ?? __('Evento archiviato') }}
                </a>
                @include('pubblico.account._stato-badge')
            </li>
        @empty
            <li class="list-group-item">{{ __('Nessuna prenotazione.') }}</li>
        @endforelse
    </ul>
    {{ $prenotazioni->links() }}

    @if ($socio->isAttivo() && $eventi->isNotEmpty())
        <h2 class="h5 mt-4">{{ __('Eventi prenotabili') }}</h2>
        <ul class="list-group">
            @foreach ($eventi as $evento)
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <a href="{{ route('pubblico.eventi.show', [$associazione->slug, $evento]) }}">{{ $evento->titolo }}</a>
                        <div>{{ $evento->data_evento->format('d/m/Y H:i') }}</div>
                    </div>
                    <form method="POST" action="{{ route('pubblico.account.tutele.prenota', [$associazione->slug, $tutela, $evento]) }}">
                        @csrf
                        <input type="hidden" name="posti" value="1">
                        @include('pubblico.eventi._scelta-tariffe', ['tariffe' => $evento->tariffe, 'massimo' => 1, 'socio' => true])
                        <button class="btn btn-primary" type="submit"
                                aria-label="{{ __('Prenota un posto per :titolo', ['titolo' => $evento->titolo]) }}">
                            {{ __('Prenota un posto') }}
                        </button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
