{{-- Campi della richiesta. $r è la richiesta o null, $soci l'elenco dei soci. --}}
<div class="row g-2">
    <div class="col-md-6"><label class="form-label" for="tipo">Cosa chiede *</label><select class="form-select" id="tipo" name="tipo" required>@foreach (\App\Models\RichiestaInteressato::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected(old('tipo', $r?->tipo) === $codice)>{{ $nome }}</option>@endforeach</select></div>
    <div class="col-md-6"><label class="form-label" for="ricevuta_il">Ricevuta il *</label><input type="date" class="form-control" id="ricevuta_il" name="ricevuta_il" value="{{ old('ricevuta_il', ($r?->ricevuta_il ?? now('Europe/Rome'))->format('Y-m-d')) }}" required></div>
    <div class="col-md-6"><label class="form-label" for="richiedente">Chi la fa *</label><input type="text" class="form-control" id="richiedente" name="richiedente" value="{{ old('richiedente', $r?->richiedente) }}" required maxlength="200"></div>
    <div class="col-md-6"><label class="form-label" for="contatto">Dove rispondere</label><input type="text" class="form-control" id="contatto" name="contatto" value="{{ old('contatto', $r?->contatto) }}" maxlength="255"></div>
    @if ($soci !== [])
        <div class="col-md-6"><label class="form-label" for="socio_id">Socio</label><select class="form-select" id="socio_id" name="socio_id"><option value="">Nessuno</option>@foreach ($soci as $id => $nome)<option value="{{ $id }}" @selected(old('socio_id', $r?->socio_id) === $id)>{{ $nome }}</option>@endforeach</select></div>
    @elseif ($r?->socio_id !== null)
        <input type="hidden" name="socio_id" value="{{ $r->socio_id }}">
    @endif
    <div class="col-12"><label class="form-label" for="dettagli">Richiesta</label><textarea class="form-control" id="dettagli" name="dettagli" rows="3" maxlength="5000">{{ old('dettagli', $r?->dettagli) }}</textarea></div>
</div>
