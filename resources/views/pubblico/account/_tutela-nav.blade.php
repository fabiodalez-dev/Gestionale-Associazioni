<nav class="d-flex flex-wrap gap-3 mb-4" aria-label="Area del minore tutelato">
    <a href="{{ route('pubblico.account.tutele.index', $associazione->slug) }}">Minori tutelati</a>
    <a href="{{ route('pubblico.account.tutele.show', [$associazione->slug, $tutela]) }}">Tessera e quote</a>
    <a href="{{ route('pubblico.account.tutele.prenotazioni', [$associazione->slug, $tutela]) }}">Prenotazioni</a>
    <a href="{{ route('pubblico.account.tutele.modifica-dati', [$associazione->slug, $tutela]) }}">Modifica dati</a>
</nav>
