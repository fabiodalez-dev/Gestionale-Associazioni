@php
    // I valori vecchi (dopo un errore di validazione) valgono solo per il form che li ha inviati
    $questoForm = old('_form') === 'piano' && (old('_piano_id') ?? '') === ($piano?->id ?? '');
    $valore = fn (string $campo, mixed $default = null) => $questoForm ? old($campo, $default) : $default;
    $tipoScelto = $valore('tipo', $piano?->tipo ?? \App\Models\PianoAbbonamento::TIPO_PERIODO);
@endphp
<form method="POST" action="{{ $azione }}" class="row g-2">
    @csrf
    @if ($metodo !== 'POST')
        @method($metodo)
    @endif
    <input type="hidden" name="_form" value="piano">
    <input type="hidden" name="_piano_id" value="{{ $piano?->id }}">
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-nome">Nome</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-nome" name="nome" maxlength="150" required value="{{ $valore('nome', $piano?->nome) }}" placeholder="es. Trimestrale, 10 ingressi, Settimana">
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-tipo">Tipo</label>
        <select class="form-select" id="{{ $prefisso }}-tipo" name="tipo">
            @foreach (\App\Models\PianoAbbonamento::TIPI as $v => $etichetta)
                <option value="{{ $v }}" @selected($tipoScelto === $v)>{{ $etichetta }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="{{ $prefisso }}-corso">Corso</label>
        <select class="form-select" id="{{ $prefisso }}-corso" name="corso_id">
            <option value="">Tutti i corsi</option>
            @foreach ($corsi as $c)
                <option value="{{ $c->id }}" @selected($valore('corso_id', $piano?->corso_id) === $c->id)>{{ $c->nome }}</option>
            @endforeach
            {{-- Il corso già collegato resta scelto anche se archiviato o eliminato --}}
            @if ($piano?->corso_id !== null && ! $corsi->contains('id', $piano->corso_id))
                <option value="{{ $piano->corso_id }}" @selected($valore('corso_id', $piano->corso_id) === $piano->corso_id)>{{ $piano->corso?->nome ?? 'Corso eliminato' }} ({{ $piano->corso?->trashed() ? 'eliminato' : 'archiviato' }})</option>
            @endif
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-mesi">Durata in mesi</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-mesi" name="durata_mesi" min="1" max="24" value="{{ $valore('durata_mesi', $piano?->durata_mesi) }}">
        <div class="form-text">Solo abbonamenti a periodo.</div>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-ingressi">Ingressi</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-ingressi" name="ingressi" min="1" max="1000" value="{{ $valore('ingressi', $piano?->ingressi) }}">
        <div class="form-text">Solo carnet.</div>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-giorni">Validità in giorni</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-giorni" name="validita_giorni" min="1" max="1000" value="{{ $valore('validita_giorni', $piano?->validita_giorni) }}">
        <div class="form-text">Per i periodi in alternativa ai mesi (7 = una settimana).</div>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-prezzo">Prezzo (€)</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-prezzo" name="prezzo" min="0" step="0.01" required value="{{ $valore('prezzo', $piano?->prezzo ?? '0.00') }}"@if (($piano?->rateScelte() ?? []) !== []) aria-describedby="{{ $prefisso }}-prezzo-aiuto"@endif>
        @if (($piano?->rateScelte() ?? []) !== [])
            <div class="form-text" id="{{ $prefisso }}-prezzo-aiuto" data-prezzo-da-rate>È la somma delle rate scelte a mano: per cambiarlo si cambiano le rate.</div>
        @endif
    </div>
    @if (\App\Support\ModalitaAsdAttiva::per(session('associazione_id')))
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-natura">Natura fiscale</label>
        <select class="form-select" id="{{ $prefisso }}-natura" name="natura">
            <option value="">Come il corso</option>
            @foreach (\App\Settings\AsdFiscoSettings::NATURE as $valoreNatura => $etichettaNatura)
                <option value="{{ $valoreNatura }}" @selected($valore('natura', $piano?->natura) === $valoreNatura)>{{ $etichettaNatura }}</option>
            @endforeach
        </select>
    </div>
    @endif
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-rate">Rate</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-rate" name="rate" min="1" max="12" value="{{ $valore('rate', $piano?->rate) }}" placeholder="1" aria-describedby="{{ $prefisso }}-rate-aiuto">
        <div class="form-text" id="{{ $prefisso }}-rate-aiuto">Solo abbonamenti a periodo. Vuoto o 1 = rata unica.</div>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-rate-ogni">Una rata ogni (mesi)</label>
        <input type="number" class="form-control" id="{{ $prefisso }}-rate-ogni" name="rate_ogni_mesi" min="1" max="12" value="{{ $valore('rate_ogni_mesi', $piano?->rate_ogni_mesi) }}" placeholder="1" aria-describedby="{{ $prefisso }}-rate-ogni-aiuto">
        <div class="form-text" id="{{ $prefisso }}-rate-ogni-aiuto">La prima rata scade all'inizio dell'iscrizione (o oggi, se è già cominciata), le altre a distanza fissa da quella.</div>
    </div>
    <div class="col-md-6">
        <label class="form-label" for="{{ $prefisso }}-fatturazione">Fatturazione</label>
        <select class="form-select" id="{{ $prefisso }}-fatturazione" name="fatturazione" aria-describedby="{{ $prefisso }}-fatturazione-aiuto">
            <option value="">Una quota per i periodi scelti (o le rate)</option>
            @foreach (\App\Models\PianoAbbonamento::FATTURAZIONI as $valoreFatturazione => $etichettaFatturazione)
                <option value="{{ $valoreFatturazione }}" @selected($valore('fatturazione', $piano?->fatturazione) === $valoreFatturazione)>{{ $etichettaFatturazione }}</option>
            @endforeach
        </select>
        <div class="form-text" id="{{ $prefisso }}-fatturazione-aiuto">Solo abbonamenti a periodo. Al mese o a trimestre: il prezzo è quello di un mese (o trimestre) e si crea una quota per ciascuno, dall'iscrizione alla fine del corso; senza durata né rate.</div>
    </div>
    @php
        $rateScelte = $questoForm
            ? array_values(array_filter((array) old('rate_scelte', []), 'is_array'))
            : array_map(fn (array $r) => ['importo' => number_format($r['importo'], 2, '.', ''), 'scadenza' => $r['scadenza']->toDateString()], $piano?->rateScelte() ?? []);
    @endphp
    <div class="col-12">
        <details @if ($rateScelte !== []) open @endif data-rate-scelte-modulo>
            <summary class="form-label mb-1">Rate con importi e date scelti a mano</summary>
            <div class="form-text mt-0 mb-2" id="{{ $prefisso }}-rate-scelte-aiuto">Solo abbonamenti a periodo, al posto delle rate uguali. Il prezzo del piano diventa la loro somma. Chi si iscrive dopo una scadenza paga quella rata subito; i servizi scelti si pagano con la prima.</div>
            <div class="row g-2">
                @for ($i = 0; $i < \App\Models\PianoAbbonamento::RATE_MASSIME; $i++)
                    <div class="col-md-6 col-xl-4">
                        <fieldset class="input-group input-group-sm" aria-describedby="{{ $prefisso }}-rate-scelte-aiuto">
                            <legend class="visually-hidden">Rata {{ $i + 1 }}</legend>
                            <span class="input-group-text" aria-hidden="true">{{ $i + 1 }}</span>
                            <input type="date" class="form-control" name="rate_scelte[{{ $i }}][scadenza]" value="{{ $rateScelte[$i]['scadenza'] ?? '' }}" aria-label="Scadenza della rata {{ $i + 1 }}">
                            <span class="input-group-text" aria-hidden="true">€</span>
                            <input type="number" class="form-control" name="rate_scelte[{{ $i }}][importo]" min="0.01" max="99999.99" step="0.01" value="{{ $rateScelte[$i]['importo'] ?? '' }}" aria-label="Importo della rata {{ $i + 1 }}">
                        </fieldset>
                    </div>
                @endfor
            </div>
        </details>
    </div>
    <div class="col-12 d-flex align-items-center gap-3">
        <div class="form-check">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" id="{{ $prefisso }}-attivo" name="attivo" value="1" @checked((bool) $valore('attivo', $piano?->attivo ?? true))>
            <label class="form-check-label" for="{{ $prefisso }}-attivo">Attivo (proposto nelle iscrizioni e negli acquisti)</label>
        </div>
        <button type="submit" class="btn btn-primary btn-sm ms-auto">{{ $etichettaInvio }}</button>
    </div>
</form>
