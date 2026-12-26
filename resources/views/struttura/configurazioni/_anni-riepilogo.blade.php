{{-- Periodo di ogni anno con le quote e le tessere che ci cadono (issue #220). Richiede $anni da ProlungaTessereStagione::riepilogo(). --}}
<ul class="mb-2">
    @foreach ($anni as $riga)
        <li>
            <strong>{{ ucfirst($riga['nome']) }}</strong>, {{ $riga['periodo'] }}:
            {{ $riga['quote'] === 1 ? 'una quota' : $riga['quote'].' quote' }} e {{ $riga['tessere'] === 1 ? 'una tessera' : $riga['tessere'].' tessere' }}.
            @if ($riga['emesse_prima'] > 0)
                <span class="d-block">{{ $riga['emesse_prima'] === 1 ? 'Una tessera è stata emessa' : $riga['emesse_prima'].' tessere sono state emesse' }} prima del {{ $riga['inizio'] }}:
                    il pulsante per prolungare non {{ $riga['emesse_prima'] === 1 ? 'la' : 'le' }} tocca. Se {{ $riga['emesse_prima'] === 1 ? 'vale' : 'valgono' }} anche per questo anno, cambia la scadenza dalla pagina Tessere.</span>
            @endif
        </li>
    @endforeach
</ul>
