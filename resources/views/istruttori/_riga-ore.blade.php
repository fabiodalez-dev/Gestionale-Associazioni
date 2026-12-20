{{-- Campi di una riga del registro ore (#103): nuova ($riga NULL) o in modifica.
     I valori inviati (old) tornano solo nel modulo che ha fallito: $rigaInErrore
     è il campo nascosto _riga del modulo respinto ('nuova' o l'id della riga). --}}
@php
    /** @var \App\Models\OreIstruttore|null $riga */
    $nuova = $riga === null;
    $rigaInErrore ??= null;
    // Senza _riga (richieste vecchie o costruite a mano) i valori vanno al modulo nuovo
    $usaOld = $nuova ? in_array($rigaInErrore, [null, 'nuova'], true) : $rigaInErrore === $riga->id;
    $valore = fn (string $campo, mixed $predefinito) => $usaOld ? old($campo, $predefinito) : $predefinito;
@endphp

<div class="row g-2">
    <div class="col-6 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="data-{{ $prefisso }}">Data *</label>
        <input type="date" class="form-control form-control-sm" id="data-{{ $prefisso }}" name="data" required
               value="{{ $valore('data', $nuova ? now()->toDateString() : $riga->data->toDateString()) }}">
    </div>
    <div class="col-6 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="ore-{{ $prefisso }}">Ore *</label>
        <input type="number" step="0.25" min="0.25" max="24" class="form-control form-control-sm" id="ore-{{ $prefisso }}" name="ore" required
               value="{{ $valore('ore', $nuova ? null : (float) $riga->ore) }}">
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-2' }}">
        <label class="form-label small mb-1" for="tariffa-{{ $prefisso }}">Tariffa (€/h)</label>
        <input type="number" step="0.01" min="0" max="999999.99" class="form-control form-control-sm" id="tariffa-{{ $prefisso }}" name="tariffa_oraria"
               value="{{ $valore('tariffa_oraria', $nuova ? null : $riga->tariffa_oraria) }}"
               placeholder="{{ $nuova ? number_format((float) $istruttore->tariffa_oraria, 2, '.', '') : '' }}">
        @if ($nuova)
            <div class="form-text">Vuota: la tariffa dell'istruttore.</div>
        @endif
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-3' }}">
        <label class="form-label small mb-1" for="evento-{{ $prefisso }}">Evento</label>
        <select class="form-select form-select-sm" id="evento-{{ $prefisso }}" name="evento_id">
            <option value="">— Nessuno —</option>
            @php $eventoScelto = $valore('evento_id', $nuova ? null : $riga->evento_id); @endphp
            @if (! $nuova && $riga->evento && ! $eventi->contains('id', $riga->evento_id))
                <option value="{{ $riga->evento->id }}" @selected($eventoScelto === $riga->evento_id)>{{ $riga->evento->data_evento?->format('d/m/Y') }} · {{ $riga->evento->titolo }}</option>
            @endif
            @foreach ($eventi as $evento)
                <option value="{{ $evento->id }}" @selected($eventoScelto === $evento->id)>{{ $evento->data_evento?->format('d/m/Y') }} · {{ $evento->titolo }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-12 {{ $nuova ? '' : 'col-md-3' }}">
        <label class="form-label small mb-1" for="descrizione-{{ $prefisso }}">Descrizione</label>
        <input type="text" class="form-control form-control-sm" id="descrizione-{{ $prefisso }}" name="descrizione" maxlength="255"
               value="{{ $valore('descrizione', $nuova ? null : $riga->descrizione) }}" placeholder="Es. corso adulti, allenamento under 14">
    </div>
</div>
