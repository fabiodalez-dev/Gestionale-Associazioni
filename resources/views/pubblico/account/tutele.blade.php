@extends('pubblico.layouts.app')

@section('title', 'Minori tutelati')

@section('content')
    <h1 class="h3 mb-4">Minori tutelati</h1>
    @include('pubblico.account._nav')

    <ul class="list-group">
        @forelse ($tutele as $tutela)
            <li class="list-group-item">
                <a href="{{ route('pubblico.account.tutele.show', [$associazione->slug, $tutela]) }}">
                    {{ $tutela->socio->nome_completo }}
                </a>
            </li>
        @empty
            <li class="list-group-item">Nessuna tutela attiva. Per registrare un collegamento rivolgiti alla segreteria.</li>
        @endforelse
    </ul>
@endsection
