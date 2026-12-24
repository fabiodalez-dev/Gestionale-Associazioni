{{-- Quantità per tariffa ed extra. Parametri: $tariffe, $massimo (posti per prenotazione), $socio (chi prenota è un socio) --}}
@foreach ($tariffe->groupBy(fn ($t) => $t->extra ? 'extra' : 'posti') as $gruppo => $voci)
    <fieldset class="mb-3">
        <legend class="form-label fs-6">{{ $gruppo === 'extra' ? __('Extra facoltativi') : __('Posti per tariffa') }}</legend>
        @foreach ($voci as $tariffa)
            @php $rimaste = $tariffa->rimaste(); $bloccata = $rimaste === 0 || ($tariffa->riservata_soci && ! $socio); @endphp
            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                <label for="tariffa_{{ $tariffa->id }}">{{ $tariffa->nome }}
                    <span class="d-block small text-muted">{{ (float) $tariffa->prezzo > 0 ? '€ '.number_format((float) $tariffa->prezzo, 2, ',', '.') : __('Gratuito') }}{{ $tariffa->riservata_soci ? ', '.__('riservata ai soci') : '' }}{{ $rimaste === 0 ? ', '.mb_strtolower(__('Esaurito')) : '' }}</span>
                </label>
                <select name="tariffe[{{ $tariffa->id }}]" id="tariffa_{{ $tariffa->id }}" class="form-select w-auto" @disabled($bloccata)>
                    @foreach (range(0, min(max(1, $massimo), $rimaste ?? PHP_INT_MAX)) as $n)
                        <option value="{{ $n }}" @selected((int) old('tariffe.'.$tariffa->id) === $n)>{{ $n }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
    </fieldset>
@endforeach
