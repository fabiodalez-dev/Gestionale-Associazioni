{{-- Campi del form corso (#111): creazione o modifica. Richiede $corso, $istruttori e $serie (serie_id => etichetta). --}}
@php
    /** @var \App\Models\Corso $corso */
    $serieScelta = old('serie_id', $corso->serie_id);
@endphp

<div class="row g-3">
    <div class="col-12 col-md-6">
        <label class="form-label" for="nome">Nome del corso *</label>
        <input type="text" class="form-control @error('nome') is-invalid @enderror" id="nome" name="nome" maxlength="150" required
               value="{{ old('nome', $corso->nome) }}" placeholder="Es. Nuoto bambini, Yoga del martedì">
        @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="disciplina">Disciplina *</label>
        <input type="text" class="form-control @error('disciplina') is-invalid @enderror" id="disciplina" name="disciplina" maxlength="150" required
               value="{{ old('disciplina', $corso->disciplina) }}">
        @error('disciplina')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="stagione">Stagione *</label>
        <input type="text" class="form-control @error('stagione') is-invalid @enderror" id="stagione" name="stagione" maxlength="20" required
               value="{{ old('stagione', $corso->stagione) }}" placeholder="2026/2027">
        @error('stagione')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">L'anno di inizio della stagione è l'anno delle quote.</div>
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="data_inizio">Inizio del corso *</label>
        <input type="date" class="form-control @error('data_inizio') is-invalid @enderror" id="data_inizio" name="data_inizio" required
               value="{{ old('data_inizio', $corso->data_inizio?->toDateString()) }}">
        @error('data_inizio')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="data_fine">Fine del corso *</label>
        <input type="date" class="form-control @error('data_fine') is-invalid @enderror" id="data_fine" name="data_fine" required
               value="{{ old('data_fine', $corso->data_fine?->toDateString()) }}">
        @error('data_fine')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12">
        <div class="form-text mt-n2">Il periodo decide i mesi e i trimestri dei piani mensili e trimestrali. Cambiarlo non modifica le quote già generate.</div>
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="istruttore_id">Istruttore</label>
        <select class="form-select @error('istruttore_id') is-invalid @enderror" id="istruttore_id" name="istruttore_id">
            <option value="">Nessuno</option>
            @foreach ($istruttori as $istruttore)
                <option value="{{ $istruttore->id }}" @selected(old('istruttore_id', $corso->istruttore_id) === $istruttore->id)>
                    {{ $istruttore->nome_completo }}@if ($istruttore->disciplina) · {{ $istruttore->disciplina }}@endif
                </option>
            @endforeach
        </select>
        @error('istruttore_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="serie_id">Lezioni (serie di eventi ricorrenti)</label>
        <select class="form-select @error('serie_id') is-invalid @enderror" id="serie_id" name="serie_id">
            <option value="">Nessuna</option>
            @if (filled($serieScelta) && ! isset($serie[$serieScelta]))
                <option value="{{ $serieScelta }}" selected>Serie collegata (eventi non più in elenco)</option>
            @endif
            @foreach ($serie as $id => $etichetta)
                <option value="{{ $id }}" @selected($serieScelta === $id)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('serie_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Le serie si creano da Eventi › Nuovo evento ricorrente.</div>
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="posti_massimi">Posti</label>
        <input type="number" min="1" max="10000" step="1" class="form-control @error('posti_massimi') is-invalid @enderror" id="posti_massimi" name="posti_massimi"
               value="{{ old('posti_massimi', $corso->posti_massimi) }}" placeholder="Senza limite">
        @error('posti_massimi')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-8 d-flex align-items-center">
        <div class="form-check form-switch">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" role="switch" value="1" id="attivo" name="attivo" @checked(old('attivo', $corso->attivo ?? true))>
            <label class="form-check-label" for="attivo">Attivo: si possono iscrivere nuovi soci</label>
        </div>
    </div>
    <div class="col-12">
        <label class="form-label" for="descrizione">Descrizione</label>
        <textarea class="form-control @error('descrizione') is-invalid @enderror" id="descrizione" name="descrizione" rows="3" maxlength="5000">{{ old('descrizione', $corso->descrizione) }}</textarea>
        @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>
