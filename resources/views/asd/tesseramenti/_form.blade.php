@php
    // I valori vecchi (dopo un errore di validazione) valgono solo per il form che li ha inviati
    $questoForm = old('_form') === 'tesseramento_sportivo' && (old('_tesseramento_id') ?? '') === ($tesseramento?->id ?? '');
    // Un array al posto di un valore (richiesta manomessa) non si ristampa: si torna al valore salvato
    $valore = fn (string $campo, mixed $default = null) => $questoForm && ! is_array($vecchio = old($campo, $default)) ? $vecchio : $default;
    $affiliazioneScelta = $valore('affiliazione_id', $tesseramento?->affiliazione_id);
@endphp
<form method="POST" action="{{ $azione }}" class="row g-2">
    @csrf
    @if ($metodo !== 'POST')
        @method($metodo)
    @endif
    <input type="hidden" name="_form" value="tesseramento_sportivo">
    <input type="hidden" name="_tesseramento_id" value="{{ $tesseramento?->id }}">
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-affiliazione">Affiliazione</label>
        <select class="form-select" id="{{ $prefisso }}-affiliazione" name="affiliazione_id">
            <option value="">Altro ente (scrivi il nome)</option>
            @foreach ($affiliazioniAttive as $affiliazione)
                <option value="{{ $affiliazione->id }}" @selected($affiliazioneScelta === $affiliazione->id)>{{ $affiliazione->etichetta() }}</option>
            @endforeach
            @if ($tesseramento?->affiliazione && ! $affiliazioniAttive->contains('id', $tesseramento->affiliazione_id))
                <option value="{{ $tesseramento->affiliazione_id }}" @selected($affiliazioneScelta === $tesseramento->affiliazione_id)>{{ $tesseramento->affiliazione->etichetta() }} (non attiva)</option>
            @endif
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-ente">Nome dell'ente</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-ente" name="ente_nome" maxlength="150" value="{{ $valore('ente_nome', $tesseramento?->affiliazione_id ? '' : $tesseramento?->ente_nome) }}">
        <div class="form-text">Solo se l'ente non è tra le affiliazioni.</div>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-stagione">{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }}</label>
        @php $stagioneScelta = (int) $valore('stagione', $tesseramento?->stagione ?? $annoSociale->corrente()); @endphp
        <select class="form-select" id="{{ $prefisso }}-stagione" name="stagione" required>
            @foreach (collect([$annoSociale->corrente() + 1, $annoSociale->corrente(), $annoSociale->corrente() - 1, $stagioneScelta])->unique()->sortDesc() as $s)
                <option value="{{ $s }}" @selected($s === $stagioneScelta)>{{ $annoSociale->etichetta($s) }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-numero">Numero tessera</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-numero" name="numero_tessera" maxlength="50" value="{{ $valore('numero_tessera', $tesseramento?->numero_tessera) }}">
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-disciplina">Disciplina</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-disciplina" name="disciplina" maxlength="100" value="{{ $valore('disciplina', $tesseramento?->disciplina) }}" placeholder="es. Pallavolo">
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-qualifica">Qualifica</label>
        <select class="form-select" id="{{ $prefisso }}-qualifica" name="qualifica_sportiva" required>
            @foreach (\App\Models\TesseramentoSportivo::QUALIFICHE as $chiave => $etichetta)
                <option value="{{ $chiave }}" @selected($valore('qualifica_sportiva', $tesseramento?->qualifica_sportiva ?? 'atleta') === $chiave)>{{ $etichetta }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-inizio">Valida dal</label>
        <input type="date" class="form-control" id="{{ $prefisso }}-inizio" name="data_inizio" value="{{ $valore('data_inizio', $tesseramento?->data_inizio?->toDateString()) }}">
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-scadenza">Scadenza</label>
        <input type="date" class="form-control" id="{{ $prefisso }}-scadenza" name="data_scadenza" value="{{ $valore('data_scadenza', $tesseramento?->data_scadenza?->toDateString()) }}">
    </div>
    <div class="col-md-4 d-flex align-items-end">
        <div class="form-check mb-2">
            <input type="hidden" name="agonista" value="0">
            <input class="form-check-input" type="checkbox" id="{{ $prefisso }}-agonista" name="agonista" value="1" @checked((bool) $valore('agonista', $tesseramento?->agonista ?? false))>
            <label class="form-check-label" for="{{ $prefisso }}-agonista">Attività agonistica</label>
        </div>
    </div>
    <div class="col-12">
        <label class="form-label" for="{{ $prefisso }}-note">Note</label>
        <textarea class="form-control" id="{{ $prefisso }}-note" name="note" rows="2" maxlength="2000">{{ $valore('note', $tesseramento?->note) }}</textarea>
    </div>
    <div class="col-12">
        <button type="submit" class="btn btn-primary btn-sm">{{ $etichettaInvio }}</button>
    </div>
</form>
