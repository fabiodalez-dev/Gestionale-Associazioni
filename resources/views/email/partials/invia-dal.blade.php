{{-- Data e ora da cui far partire l'invio. Vuoto = subito. $programmata c'è solo quando si modifica. --}}
<label class="form-label" for="invia_dal">Invia a partire dal{{ $programmata !== null ? ' *' : '' }}</label>
<input type="datetime-local" class="form-control @error('invia_dal') is-invalid @enderror" id="invia_dal" name="invia_dal" style="max-width: 260px;"
       min="{{ now(\App\Models\ComunicazioneProgrammata::FUSO)->format('Y-m-d\TH:i') }}" @required($programmata !== null)
       value="{{ old('invia_dal', $programmata?->invia_dal->copy()->timezone(\App\Models\ComunicazioneProgrammata::FUSO)->format('Y-m-d\TH:i')) }}">
@error('invia_dal')<div class="invalid-feedback">{{ $message }}</div>@enderror
<div class="form-text">
    Ora italiana.{{ $programmata !== null ? '' : ' Lascia vuoto per inviare subito.' }}
    L'invio parte entro pochi minuti dall'ora scelta e rispetta il limite orario. I destinatari si calcolano in quel momento.
</div>
