{{--
    Corpo della card tessera condiviso dai formati di stampa piccoli (issue #47):
    CR80 (85,6 × 54 mm) e A4 da 10 biglietti (85 × 55 mm).
    Riceve $pagina (TesseraPdfRenderer::datiCard), $associazione e $logoImg.
    Gli stili (.tc-*) sono in tessere/partials/card-pdf-stili.
--}}
@php
    $tessera = $pagina['tessera'];
    $socio = $pagina['socio'];
@endphp
<table class="tc-header">
    <tr>
        @if ($logoImg !== '')
        <td class="tc-logo">{!! $logoImg !!}</td>
        @endif
        <td class="tc-assoc">{{ $associazione->nome }}</td>
        <td class="tc-anno">Tessera {{ $tessera->anno_validita }}</td>
    </tr>
</table>
<table class="tc-body">
    <tr>
        @if (($pagina['fotoUri'] ?? '') !== '')
        <td class="tc-foto"><img src="{{ $pagina['fotoUri'] }}" alt=""></td>
        @endif
        <td class="tc-dati">
            <div class="tc-nome">{{ $socio->nome_completo }}</div>
            <div>N. socio <strong>{{ $socio->numero_socio }}</strong></div>
            <div>N. tessera <strong>{{ $tessera->numero_tessera }}</strong></div>
            <div class="tc-scadenza">Valida fino al {{ $pagina['validoFinoAl'] }}</div>
        </td>
        <td class="tc-qr"><img src="{{ $pagina['qrUri'] }}" alt=""></td>
    </tr>
</table>
@if (($pagina['testoRidotto'] ?? '') !== '')
<div class="tc-testo">{{ $pagina['testoRidotto'] }}</div>
@endif
