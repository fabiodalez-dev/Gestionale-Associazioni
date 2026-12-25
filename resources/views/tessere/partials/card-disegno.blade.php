{{--
    Un lato della tessera disegnata nell'editor (issue #209). Riceve $lato
    (ImpaginaTessera): posizioni in mm e righe di testo già calcolate, colori
    già controllati. Sta in un riquadro con position e overflow: hidden.
--}}
@php $mm = fn (float $valore): string => number_format($valore, 3, '.', '').'mm'; @endphp
<div class="td-fondo" style="background-color: {{ $lato['colore'] }};"></div>
@foreach ($lato['pezzi'] as $pezzo)
@if ($pezzo['tipo'] === 'testo')
<div class="td-testo" style="left: {{ $mm($pezzo['x']) }}; top: {{ $mm($pezzo['y']) }}; width: {{ $mm($pezzo['w']) }}; height: {{ $mm($pezzo['h']) }}; line-height: {{ $mm($pezzo['h']) }}; font-size: {{ number_format($pezzo['punti'], 2, '.', '') }}pt; color: {{ $pezzo['colore'] }}; text-align: {{ $pezzo['allinea'] }}; font-weight: {{ $pezzo['grassetto'] ? 'bold' : 'normal' }};">{{ $pezzo['testo'] }}</div>
@elseif ($pezzo['tipo'] === 'immagine')
<div class="td-riquadro" style="left: {{ $mm($pezzo['x']) }}; top: {{ $mm($pezzo['y']) }}; width: {{ $mm($pezzo['w']) }}; height: {{ $mm($pezzo['h']) }};"><img src="{{ $pezzo['src'] }}" alt="" style="left: {{ $mm($pezzo['ix']) }}; top: {{ $mm($pezzo['iy']) }}; width: {{ $mm($pezzo['iw']) }}; height: {{ $mm($pezzo['ih']) }};"></div>
@else
<div class="td-riquadro" style="left: {{ $mm($pezzo['x']) }}; top: {{ $mm($pezzo['y']) }}; width: {{ $mm($pezzo['w']) }}; height: {{ $mm($pezzo['h']) }}; background-color: {{ $pezzo['colore'] }};"></div>
@endif
@endforeach
