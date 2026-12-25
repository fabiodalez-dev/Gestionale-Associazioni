{{-- Filtri in corso come campi nascosti, senza l'ordine: è il form a sceglierlo, e si ricorda (#207) --}}
<input type="hidden" name="ricorda" value="1">
@foreach (\Illuminate\Support\Arr::except($filtri, ['ordina']) as $chiave => $valore)
    @foreach ((array) $valore as $v)
        <input type="hidden" name="{{ $chiave }}{{ is_array($valore) ? '[]' : '' }}" value="{{ $v }}">
    @endforeach
@endforeach
@if ($presetCorrente)
    <input type="hidden" name="preset_id" value="{{ $presetCorrente->id }}">
@endif
