{{-- Campi di un risultato: $indicatore (null se nuovo), $suffisso per gli id --}}
@php
    $suo = $errors->any() && old('_form') === 'risultato-'.$suffisso;
    $scritto = fn (string $campo, ?string $valore): string => (string) ($suo ? old($campo) : $valore);
@endphp
<input type="hidden" name="_form" value="risultato-{{ $suffisso }}">
<div class="row g-2 mb-2">
    <div class="col-12"><label class="form-label mb-0" for="nome-{{ $suffisso }}">Cosa si conta</label><input type="text" class="form-control form-control-sm" id="nome-{{ $suffisso }}" name="nome" value="{{ $scritto('nome', $indicatore?->nome) }}" maxlength="150" placeholder="Rifiuti raccolti" required></div>
    <div class="col-6"><label class="form-label mb-0" for="unita-{{ $suffisso }}">Unità di misura</label><input type="text" class="form-control form-control-sm" id="unita-{{ $suffisso }}" name="unita" value="{{ $scritto('unita', $indicatore?->unita) }}" maxlength="40" placeholder="kg" required></div>
    <div class="col-6"><label class="form-label mb-0" for="previsto-{{ $suffisso }}">Previsto (facoltativo)</label><input type="text" inputmode="decimal" class="form-control form-control-sm" id="previsto-{{ $suffisso }}" name="valore_previsto" value="{{ $scritto('valore_previsto', $indicatore?->valore_previsto === null ? null : \App\Models\IndicatoreProgetto::numero($indicatore->valore_previsto)) }}" maxlength="14"></div>
    <div class="col-12"><div class="form-check">
        <input type="hidden" name="pubblico" value="0">
        <input type="checkbox" class="form-check-input" id="pubblico-{{ $suffisso }}" name="pubblico" value="1" @checked($suo ? old('pubblico') : $indicatore?->pubblico) aria-describedby="aiuto-pubblico-{{ $suffisso }}">
        <label class="form-check-label" for="pubblico-{{ $suffisso }}">Mostralo nel bilancio sociale e nella pagina Trasparenza</label>
        <div class="form-text" id="aiuto-pubblico-{{ $suffisso }}">Chiunque legge il nome del progetto, quello del risultato e i valori: non scrivere nomi di persone. Se il progetto è in bozza non si vede.</div>
    </div></div>
</div>
