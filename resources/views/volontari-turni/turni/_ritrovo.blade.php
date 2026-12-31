{{-- Dove ci si trova: luogo e, se c'è, il punto sulla mappa --}}
@php $ritrovo = $turno->ritrovo(); @endphp
@if ($ritrovo !== null)
    {{ $ritrovo['luogo'] }}@if ($ritrovo['mappa'] !== null) <a href="{{ $ritrovo['mappa'] }}" target="_blank" rel="noopener noreferrer">Apri il ritrovo sulla mappa</a>@endif
@endif
