{{-- Cornice delle pagine dei soci: area soci, account collegato o account del tutore ($pagina, App\Support\SocioInPagina). --}}
@extends($account ? 'pubblico.layouts.app' : 'area-soci.layouts.app')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2">@yield('title')</h1>
        @if ($tutela)
            <div class="text-muted">{{ $socio->nome_completo }}</div>
        @endif
    </div>
    @if ($account)
        @include('pubblico.account._nav')
    @endif
    @if ($tutela)
        @include('pubblico.account._tutela-nav')
    @endif
    @yield('pagina')
@endsection
