{{-- Campi di una riga del registro ore (#103): nuova ($riga NULL) o in modifica. --}}
@php
    /** @var \App\Models\OreIstruttore|null $riga */
    $nuova = $riga === null;
@endphp

<div class="row g-2">
    <div class="col-6 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="data-{{ $prefisso }}">Data *</label>
        <input type="date" class="form-control form-control-sm" id="data-{{ $prefisso }}" name="data" required
               value="{{ $nuova ? old('data', now()->toDateString()) : $riga->data->toDateString() }}">
    </div>
    <div class="col-6 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="ore-{{ $prefisso }}">Ore *</label>
        <input type="number" step="0.25" min="0.25" max="24" class="form-control form-control-sm" id="ore-{{ $prefisso }}" name="ore" required
               value="{{ $nuova ? old('ore') : (float) $riga->ore }}">
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="tariffa-{{ $prefisso }}">Tariffa (€/h)</label>
        <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="tariffa-{{ $prefisso }}" name="tariffa_oraria"
               value="{{ $nuova ? old('tariffa_oraria') : $riga->tariffa_oraria }}"
               placeholder="{{ $nuova ? number_format((float) $istruttore->tariffa_oraria, 2, '.', '') : '' }}">
        @if ($nuova)
            <div class="form-text">Vuota: la tariffa dell'istruttore.</div>
        @endif
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-3' }}">
        <label class="form-label small mb-1" for="evento-{{ $prefisso }}">Evento</label>
        <select class="form-select form-select-sm" id="evento-{{ $prefisso }}" name="evento_id">
            <option value="">— Nessuno —</option>
            @php $eventoScelto = $nuova ? old('evento_id') : $riga->evento_id; @endphp
            @if (! $nuova && $riga->evento && ! $eventi->contains('id', $riga->evento_id))
                <option value="{{ $riga->evento->id }}" selected>{{ $riga->evento->data_evento?->format('d/m/Y') }} · {{ $riga->evento->titolo }}</option>
            @endif
            @foreach ($eventi as $evento)
                <option value="{{ $evento->id }}" @selected($eventoScelto === $evento->id)>{{ $evento->data_evento?->format('d/m/Y') }} · {{ $evento->titolo }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-3' }}">
        <label class="form-label small mb-1" for="descrizione-{{ $prefisso }}">Descrizione</label>
        <input type="text" class="form-control form-control-sm" id="descrizione-{{ $prefisso }}" name="descrizione" maxlength="255"
               value="{{ $nuova ? old('descrizione') : $riga->descrizione }}" placeholder="Es. corso adulti, allenamento under 14">
    </div>
</div>
