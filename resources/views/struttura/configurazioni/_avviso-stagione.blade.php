{{--
    Passaggio al tesseramento a stagione a metà anno (modalità ASD/SSD,
    issue #83): tessere dell'anno sociale in corso (o successivo) che
    scadono prima della fine della loro stagione, con il prolungamento in
    un clic. Lo stesso con l'anno sociale (issue #220). Richiede $associazione.
--}}
@php
    $daProlungare = app(\App\Services\Asd\ProlungaTessereStagione::class)->daProlungare($associazione);
@endphp
@if ($daProlungare !== null && $daProlungare['totale'] > 0)
    @php
        $annoSocialeAvviso = \App\Services\Tessere\AnnoSociale::per($associazione);
        $nomeAnno = $annoSocialeAvviso->nome();
        $dellAnno = $annoSocialeAvviso->sociale() ? "dell'anno sociale" : 'della stagione';
    @endphp
    <div class="alert alert-warning mt-4 mb-0" role="alert" data-avviso-stagione>
        <div class="fw-semibold mb-1">
            <i class="bi bi-exclamation-triangle me-1"></i>{{ $daProlungare['totale'] === 1 ? 'Una tessera scade' : $daProlungare['totale'].' tessere scadono' }} prima della fine {{ $dellAnno }}
        </div>
        <p class="mb-2">
            {{ $annoSocialeAvviso->sociale() ? "L'anno della tessera è quello in cui comincia l'anno sociale." : "Con il tesseramento a stagione l'anno della tessera è quello in cui comincia la stagione." }} Le tessere emesse prima del cambio
            scadono ancora alla vecchia data e, fino a fine {{ $nomeAnno }}, i soci risulterebbero senza tessera valida:
        </p>
        <ul class="mb-2">
            @foreach ($daProlungare['per_anno'] as $anno => $conteggio)
                <li>{{ $nomeAnno }} {{ $annoSocialeAvviso->etichetta($anno) }}: {{ $conteggio }} {{ $conteggio === 1 ? 'tessera' : 'tessere' }}, fine {{ $nomeAnno }} {{ $annoSocialeAvviso->fine($anno)->format('d/m/Y') }}</li>
            @endforeach
        </ul>
        <form method="POST" action="{{ route('configurazioni.asd.prolunga-tessere') }}" class="mb-0"
              data-conferma="Portare {{ $daProlungare['totale'] }} {{ $daProlungare['totale'] === 1 ? 'tessera' : 'tessere' }} a fine {{ $nomeAnno }}?">
            @csrf
            <button type="submit" class="btn btn-sm btn-warning"><i class="bi bi-calendar-check me-1"></i>Prolunga le tessere a fine {{ $nomeAnno }}</button>
            <span class="text-muted small ms-2">Le tessere annullate e quelle a scadenza annuale non cambiano.</span>
        </form>
    </div>
@endif
