{{-- Campi di un'azione esterna; $azione è null per una nuova --}}
<div class="col-md-6"><label class="form-label" for="nome">Nome del pulsante *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $azione?->nome) }}" required maxlength="60"></div>
<div class="col-md-6"><label class="form-label" for="url">Indirizzo del programma *</label><input type="url" class="form-control" id="url" name="url" value="{{ old('url', $azione?->url) }}" required maxlength="500" placeholder="https://…"></div>
<fieldset class="col-12"><legend class="form-label fs-6">Icona *</legend>
    <div class="d-flex flex-wrap gap-2">
        @foreach (\App\Models\AzioneEsterna::ICONE as $icona => $etichetta)
            <input type="radio" class="btn-check" id="i-{{ $loop->index }}" name="icona" value="{{ $icona }}" required @checked($icona === old('icona', $azione?->icona ?? 'bi-box-arrow-up-right'))>
            <label class="btn btn-outline-secondary" for="i-{{ $loop->index }}"><i class="bi {{ $icona }} me-1"></i>{{ $etichetta }}</label>
        @endforeach
    </div></fieldset>
<fieldset class="col-12"><legend class="form-label fs-6">Dove compare</legend>
    @foreach (\App\Models\AzioneEsterna::POSIZIONI as $codice => $etichetta)
        <div class="form-check"><input type="checkbox" class="form-check-input" id="p-{{ $codice }}" name="posizioni[]" value="{{ $codice }}" @checked(in_array($codice, (array) old('posizioni', $azione?->posizioni ?? []), true))><label class="form-check-label" for="p-{{ $codice }}">{{ $etichetta }}</label></div>
    @endforeach
    <div class="form-text">Nell'elenco il pulsante compare dopo aver scelto i soci con le caselle, che da telefono non ci sono.</div></fieldset>
