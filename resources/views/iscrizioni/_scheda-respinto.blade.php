{{-- Che cosa fare della scheda di chi è respinto (#260): $id, $campo, $conserva, $spento?, $soloConserva? --}}
<label class="form-label mb-1" for="{{ $id }}">Scheda di chi è respinto</label>
<select name="{{ $campo }}" id="{{ $id }}" class="form-select scelta-scheda" aria-describedby="{{ $id }}-aiuto" @disabled($spento ?? false)>
    <option value="0" @selected(! $conserva) @disabled($soloConserva ?? false)>Elimina definitivamente la scheda</option>
    <option value="1" @selected($conserva)>Conserva la scheda come «Non ammesso»</option>
</select>
<div class="form-text" id="{{ $id }}-aiuto">
    Eliminata, non si recupera. Conservata, resta fuori dai soci e dopo il tempo scelto in Registri privacy, Conservazione, ti viene segnalata da cancellare; finché c'è, la persona non può rifare la domanda dal sito con la stessa email.
</div>
