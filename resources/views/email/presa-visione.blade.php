<p>Ciao {{ $nome }},</p>
<p>{{ $promemoria ? 'ti ricordiamo che c\'è' : 'c\'è' }} un testo da leggere{{ $minorenne ? ' per '.$socio->nome_completo : '' }}: <strong>{{ $versione->titolo }}</strong>, in vigore dal {{ $versione->valida_dal?->format('d/m/Y') }}.</p>
@if ($versione->novita)
<p><strong>Cosa cambia:</strong><br>{!! nl2br(e($versione->novita)) !!}</p>
@endif
<p>Aprilo e conferma di averlo letto. La conferma non è un consenso e, se non confermi, non cambia niente.</p>
<p><a href="{{ $link }}">Leggi il testo</a></p>
<p>Il link è personale: non inoltrarlo.</p>
