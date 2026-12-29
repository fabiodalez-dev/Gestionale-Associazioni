<nav class="d-flex flex-wrap gap-3 mb-4" aria-label="{{ __('Area del minore tutelato') }}">
    <a href="{{ route('pubblico.account.tutele.index', $associazione->slug) }}">{{ __('Minori tutelati') }}</a>
    <a href="{{ route('pubblico.account.tutele.show', [$associazione->slug, $tutela]) }}">{{ __('Tessera e quote') }}</a>
    <a href="{{ route('pubblico.account.tutele.prenotazioni', [$associazione->slug, $tutela]) }}">{{ __('Prenotazioni') }}</a>
    <a href="{{ route('pubblico.account.tutele.modifica-dati', [$associazione->slug, $tutela]) }}">{{ __('Modifica dati') }}</a>
    @if ($tutela->socio->partecipaAllaVitaSociale())
        <a href="{{ route('pubblico.account.tutele.documenti', [$associazione->slug, $tutela]) }}">{{ __('Documenti') }}</a>
    @endif
    @if ($tutela->socio->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\SegreteriaSettings::class)->attiva)
        <a href="{{ route('pubblico.account.tutele.segreteria', [$associazione->slug, $tutela]) }}">{{ __('Scrivi alla segreteria') }}</a>
    @endif
    @if ($tutela->socio->partecipaAllaVitaSociale() && \App\Services\EventiVita\PassaggiAuto::attivi($associazione))
        <a href="{{ route('pubblico.account.tutele.passaggi', [$associazione->slug, $tutela]) }}">{{ __('Passaggi in auto') }}</a>
    @endif
    @if ($tutela->socio->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\AppuntamentiSettings::class)->attivi)
        <a href="{{ route('pubblico.account.tutele.appuntamenti', [$associazione->slug, $tutela]) }}">{{ __('Appuntamenti con la segreteria') }}</a>
    @endif
    @if ($tutela->socio->partecipaAllaVitaSociale() && $associazione->impostazioni(\App\Settings\PrestitiSettings::class)->attivi)
        <a href="{{ route('pubblico.account.tutele.prestiti', [$associazione->slug, $tutela]) }}">{{ __('Prestiti') }}</a>
    @endif
    @if ($associazione->asd()->attiva)
        <a href="{{ route('pubblico.account.tutele.convocazioni', [$associazione->slug, $tutela]) }}">{{ __('Convocazioni') }}</a>
    @endif
    @if (app(\App\Services\Asd\SchedeMinori::class)->raggiungibile($tutela->socio))
        <a href="{{ route('pubblico.account.tutele.scheda', [$associazione->slug, $tutela]) }}">{{ __('Scheda riservata') }}</a>
    @endif
</nav>
