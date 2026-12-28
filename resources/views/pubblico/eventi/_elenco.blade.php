{{--
    Risultati del catalogo eventi: inclusi dalla pagina e restituiti da soli
    alle richieste con header X-Elenco-Eventi (filtri senza ricaricare).
--}}
@php
    /** @var \Illuminate\Pagination\LengthAwarePaginator $eventi */
@endphp
<p class="visually-hidden" data-riepilogo-eventi>
    @if ($eventi->total() === 0)
        {{ __('Nessun evento trovato.') }}
    @else
        {{ $eventi->total() }} {{ $eventi->total() === 1 ? __('evento trovato') : __('eventi trovati') }}.
    @endif
</p>

@if ($eventi->isEmpty())
    <div class="text-center text-muted py-5">
        <i class="bi bi-calendar-x display-5 d-block mb-2"></i>
        @if ($filtriAttivi)
            {{ __('Nessun evento corrisponde ai filtri scelti.') }}
            <div class="mt-2">
                <a href="{{ route('pubblico.eventi.index', ['associazione' => $associazione->slug] + $dentro) }}" data-azzera-filtri>{{ __('Mostra tutti gli eventi') }}</a>
            </div>
        @else
            {{ __('Nessun evento in programma al momento. Torna a trovarci presto!') }}
        @endif
    </div>
@else
    <div class="row g-4">
        @foreach ($eventi as $evento)
            <div class="col-12 col-md-6 col-lg-4">
                @include('pubblico.eventi._card', ['evento' => $evento, 'associazione' => $associazione])
            </div>
        @endforeach
    </div>

    @if ($eventi->hasPages())
        <div class="d-flex justify-content-center mt-4" data-paginazione-eventi>
            {{ $eventi->links() }}
        </div>
    @endif
@endif
