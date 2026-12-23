<nav class="d-flex flex-wrap gap-3 mb-4" aria-label="{{ __('Area del minore tutelato') }}">
    <a href="{{ route('pubblico.account.tutele.index', $associazione->slug) }}">{{ __('Minori tutelati') }}</a>
    <a href="{{ route('pubblico.account.tutele.show', [$associazione->slug, $tutela]) }}">{{ __('Tessera e quote') }}</a>
    <a href="{{ route('pubblico.account.tutele.prenotazioni', [$associazione->slug, $tutela]) }}">{{ __('Prenotazioni') }}</a>
    <a href="{{ route('pubblico.account.tutele.modifica-dati', [$associazione->slug, $tutela]) }}">{{ __('Modifica dati') }}</a>
</nav>
