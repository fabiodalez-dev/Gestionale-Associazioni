{{-- Dati del contributo: creazione ($contributo null) e modifica --}}
@php
    $data = fn (string $campo) => old($campo, $contributo?->{$campo}?->toDateString());
    $testo = fn (string $campo) => old($campo, $contributo?->{$campo});
    $adempimenti = [
        'redatto_il' => 'Rendiconto redatto il', 'trasmesso_il' => 'Trasmesso il', 'pubblicato_il' => 'Pubblicato il',
        'comunicato_il' => 'Pubblicazione comunicata il', 'accantonamento_rendicontato_il' => 'Accantonamento rendicontato il',
    ];
@endphp
@csrf
<div class="row g-3">
    <div class="col-6 col-md-3">
        <label class="form-label" for="anno_finanziario">Anno finanziario *</label>
        <input type="number" class="form-control" id="anno_finanziario" name="anno_finanziario" min="2006" max="{{ \App\Support\OraItaliana::oggi()->year }}" value="{{ $testo('anno_finanziario') }}" required>
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="importo_contributo">Importo ricevuto *</label>
        <input type="number" step="0.01" min="0.01" class="form-control" id="importo_contributo" name="importo" value="{{ $testo('importo') }}" required>
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="data_percezione">Accreditato il *</label>
        <input type="date" class="form-control" id="data_percezione" name="data_percezione" value="{{ $data('data_percezione') }}" required>
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="spese_dal">Elenco pubblicato il</label>
        <input type="date" class="form-control" id="spese_dal" name="spese_dal" value="{{ $data('spese_dal') }}">
        <div class="form-text">Elenco definitivo dell'Agenzia delle entrate, per includere le spese prima dell'accredito.</div>
    </div>
    @if ($contributo)
        <div class="col-6 col-md-3">
            <label class="form-label" for="accantonamento">Accantonamento</label>
            <input type="number" step="0.01" min="0" class="form-control" id="accantonamento" name="accantonamento" value="{{ $testo('accantonamento') }}">
        </div>
        <div class="col-12 col-md-9">
            <label class="form-label" for="delibera">Delibera dell'accantonamento</label>
            <input type="text" class="form-control" id="delibera" name="delibera" maxlength="255" value="{{ $testo('delibera') }}" placeholder="organo, data e numero del verbale">
        </div>
        <div class="col-12">
            <label class="form-label" for="finalita_accantonamento">Finalità dell'accantonamento</label>
            <textarea class="form-control" id="finalita_accantonamento" name="finalita_accantonamento" rows="2" maxlength="5000">{{ $testo('finalita_accantonamento') }}</textarea>
        </div>
        <div class="col-12">
            <label class="form-label" for="relazione">Relazione illustrativa</label>
            <textarea class="form-control" id="relazione" name="relazione" rows="8" maxlength="20000">{{ $testo('relazione') }}</textarea>
            <div class="form-text">Se il rendiconto va pubblicato, la relazione non deve contenere dati personali.</div>
        </div>
        @foreach ($adempimenti as $campo => $etichetta)
            <div class="col-6 col-md-4">
                <label class="form-label" for="{{ $campo }}">{{ $etichetta }}</label>
                <input type="date" class="form-control" id="{{ $campo }}" name="{{ $campo }}" value="{{ $data($campo) }}">
            </div>
        @endforeach
    @endif
</div>
<button type="submit" class="btn btn-primary mt-3">Salva</button>
