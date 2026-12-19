{{--
    Campi di un piano tariffario (#111), per l'aggiunta o la modifica.
    Parametri: $piano (PianoCorso|null), $prefisso (id univoco del modulo),
    $pianoInErrore (valore di _piano rimandato dopo un rifiuto: il modulo
    che coincide si riapre con i valori inviati e gli errori).
--}}
@php
    $usaOld = $pianoInErrore === $prefisso;
    $valore = fn (string $campo, $predefinito = null) => $usaOld ? old($campo, $predefinito) : $predefinito;
    $tipoScelto = $valore('tipo', $piano?->tipo ?? \App\Models\PianoCorso::TIPO_MENSILE);
    $rate = array_values((array) ($usaOld ? old('rate', []) : ($piano?->rate ?? [])));
    $righeRate = max(count($rate) + ($piano === null ? 0 : 1), 3);
    $errore = fn (string $campo) => $usaOld ? $errors->first($campo) : null;
@endphp

<input type="hidden" name="_piano" value="{{ $prefisso }}">
<div class="row g-2" data-piano>
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="tipo-{{ $prefisso }}">Tipo *</label>
        <select class="form-select form-select-sm @if ($errore('tipo')) is-invalid @endif" id="tipo-{{ $prefisso }}" name="tipo" data-piano-tipo required>
            @foreach (\App\Models\PianoCorso::TIPI as $tipo => $etichetta)
                <option value="{{ $tipo }}" @selected($tipoScelto === $tipo)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @if ($errore('tipo'))<div class="invalid-feedback">{{ $errore('tipo') }}</div>@endif
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="nome-{{ $prefisso }}">Nome</label>
        <input type="text" class="form-control form-control-sm @if ($errore('nome')) is-invalid @endif" id="nome-{{ $prefisso }}" name="nome" maxlength="100"
               value="{{ $valore('nome', $piano?->nome) }}" placeholder="Es. Ridotto under 14">
        @if ($errore('nome'))<div class="invalid-feedback">{{ $errore('nome') }}</div>@endif
    </div>
    <div class="col-12 col-md-4" data-piano-importo @if ($tipoScelto === \App\Models\PianoCorso::TIPO_RATEIZZATO) hidden @endif>
        <label class="form-label small mb-1" for="importo-{{ $prefisso }}">Importo per periodo (€) *</label>
        <input type="text" inputmode="decimal" class="form-control form-control-sm @if ($errore('importo')) is-invalid @endif" id="importo-{{ $prefisso }}" name="importo"
               value="{{ $valore('importo', $piano?->importo) }}" placeholder="Al mese, a trimestre o per la stagione">
        @if ($errore('importo'))<div class="invalid-feedback">{{ $errore('importo') }}</div>@endif
    </div>
    <div class="col-12" data-piano-rate @if ($tipoScelto !== \App\Models\PianoCorso::TIPO_RATEIZZATO) hidden @endif>
        <div class="small fw-semibold mb-1">Rate (importo e scadenza)</div>
        @if ($errore('rate'))<div class="text-danger small mb-1">{{ $errore('rate') }}</div>@endif
        <div data-piano-righe>
            @for ($i = 0; $i < $righeRate; $i++)
                <div class="row g-2 mb-1">
                    <div class="col-6 col-md-4">
                        <input type="text" inputmode="decimal" class="form-control form-control-sm @if ($errore("rate.$i.importo")) is-invalid @endif" name="rate[{{ $i }}][importo]"
                               value="{{ $rate[$i]['importo'] ?? '' }}" placeholder="Importo rata {{ $i + 1 }}" aria-label="Importo rata {{ $i + 1 }}">
                        @if ($errore("rate.$i.importo"))<div class="invalid-feedback">{{ $errore("rate.$i.importo") }}</div>@endif
                    </div>
                    <div class="col-6 col-md-4">
                        <input type="date" class="form-control form-control-sm @if ($errore("rate.$i.scadenza")) is-invalid @endif" name="rate[{{ $i }}][scadenza]"
                               value="{{ $rate[$i]['scadenza'] ?? '' }}" aria-label="Scadenza rata {{ $i + 1 }}">
                        @if ($errore("rate.$i.scadenza"))<div class="invalid-feedback">{{ $errore("rate.$i.scadenza") }}</div>@endif
                    </div>
                </div>
            @endfor
        </div>
        <button type="button" class="btn btn-link btn-sm px-0" data-piano-aggiungi-rata><i class="bi bi-plus me-1"></i>Aggiungi rata</button>
        <div class="form-text">Le righe lasciate vuote non contano. Al massimo {{ \App\Models\PianoCorso::MAX_RATE }} rate.</div>
    </div>
    <div class="col-12">
        <div class="form-check form-switch">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" role="switch" value="1" id="attivo-{{ $prefisso }}" name="attivo" @checked($valore('attivo', $piano?->attivo ?? true))>
            <label class="form-check-label small" for="attivo-{{ $prefisso }}">Attivo: proposto alle nuove iscrizioni</label>
        </div>
    </div>
</div>
