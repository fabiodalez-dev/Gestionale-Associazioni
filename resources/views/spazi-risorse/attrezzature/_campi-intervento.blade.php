{{-- Campi di un intervento: $controllo (null se è fuori programma), $modulo (nome del modulo), $metodi --}}
@php($vecchio = fn (string $campo, mixed $valore = null) => old('_modulo') === $modulo ? old($campo) : $valore)
<input type="hidden" name="_modulo" value="{{ $modulo }}">
@if ($controllo !== null)
    <input type="hidden" name="controllo_id" value="{{ $controllo->id }}">
@endif
<div class="row g-2">
    @if ($controllo === null)
        <div class="col-md-6">
            <label class="form-label" for="{{ $modulo }}-descrizione">Che cosa è stato fatto</label>
            <input type="text" class="form-control" id="{{ $modulo }}-descrizione" name="descrizione" maxlength="150" required value="{{ $vecchio('descrizione') }}">
        </div>
    @endif
    <div class="col-6 col-md-3">
        <label class="form-label" for="{{ $modulo }}-data">Fatto il</label>
        <input type="date" class="form-control" id="{{ $modulo }}-data" name="data" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" required value="{{ $vecchio('data', \App\Support\OraItaliana::oggi()->toDateString()) }}">
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="{{ $modulo }}-costo">Costo (€)</label>
        <input type="text" inputmode="decimal" class="form-control" id="{{ $modulo }}-costo" name="costo" placeholder="0,00" value="{{ $vecchio('costo') }}">
    </div>
    @if ($controllo !== null)
        <div class="col-md-6">
            <label class="form-label" for="{{ $modulo }}-prossima">Prossima data</label>
            <input type="date" class="form-control" id="{{ $modulo }}-prossima" name="prossima_data" value="{{ $vecchio('prossima_data') }}" aria-describedby="{{ $modulo }}-prossima-aiuto">
            <div class="form-text" id="{{ $modulo }}-prossima-aiuto">{{ $controllo->ogni_mesi === null ? 'Lasciala vuota se il controllo è finito.' : 'Vuota: '.$controllo->ogni_mesi.' mesi dopo la data dell\'intervento.' }}</div>
        </div>
    @endif
    <div class="col-12">
        <label class="form-label" for="{{ $modulo }}-nota">Nota</label>
        <textarea class="form-control" id="{{ $modulo }}-nota" name="nota" rows="2" maxlength="5000">{{ $vecchio('nota') }}</textarea>
    </div>
    <div class="col-md-6">
        <label class="form-label" for="{{ $modulo }}-file">Fattura, ricevuta o verbale</label>
        <input type="file" class="form-control" id="{{ $modulo }}-file" name="file">
        @include('partials.scatta-foto', ['per' => $modulo.'-file'])
        <div class="form-text">Fino a 20 MB. Altri file si aggiungono dopo.</div>
    </div>
    @can('create', \App\Models\Movimento::class)
        <div class="col-6 col-md-3">
            <label class="form-label" for="{{ $modulo }}-metodo">Uscita in prima nota</label>
            <select class="form-select" id="{{ $modulo }}-metodo" name="metodo" aria-describedby="{{ $modulo }}-metodo-aiuto">
                <option value="">Non registrare</option>
                @foreach ($metodi as $metodo)<option value="{{ $metodo }}" @selected($vecchio('metodo') === $metodo)>{{ ucfirst($metodo) }}</option>@endforeach
            </select>
            <div class="form-text" id="{{ $modulo }}-metodo-aiuto">Non serve se la fattura è già registrata nel gestionale.</div>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label" for="{{ $modulo }}-pagato">Pagato il</label>
            <input type="date" class="form-control" id="{{ $modulo }}-pagato" name="pagato_il" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ $vecchio('pagato_il') }}" aria-describedby="{{ $modulo }}-pagato-aiuto">
            <div class="form-text" id="{{ $modulo }}-pagato-aiuto">Vuota: il giorno dell'intervento.</div>
        </div>
    @endcan
    <div class="col-12"><button type="submit" class="btn btn-primary">Registra</button></div>
</div>
