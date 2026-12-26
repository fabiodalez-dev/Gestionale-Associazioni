@extends('layouts.app')

@section('title', 'Richiesta di consultazione')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">{{ $libro }}</h1>
    <div class="d-flex flex-wrap gap-2">
        @if ($richiesta->socio) @can('view', $richiesta->socio) <a href="{{ route('soci.show', $richiesta->socio) }}" class="btn btn-outline-primary">Scheda del socio</a> @endcan @endif
        <a href="{{ route('consultazioni.index') }}" class="btn btn-outline-secondary">Torna alle richieste</a>
    </div>
</div>

<div class="card mb-4"><div class="card-body">
    <p class="mb-1"><strong>{{ $richiesta->richiedente }}</strong>, {{ $richiesta->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($richiesta->entro_il) · rispondere entro il {{ $richiesta->entro_il->format('d/m/Y') }}@endif</p>
    @if ($richiesta->socio && ! $richiesta->socio->partecipaAllaVitaSociale()) <p class="text-danger mb-1">Oggi non è più tra i soci: una copia non si aprirebbe.</p> @endif
    <p class="mb-0 text-break">{!! $richiesta->dettagli ? nl2br(e($richiesta->dettagli)) : '<span class="text-muted">Nessun dettaglio.</span>' !!}</p>
    @if ($richiesta->chiusa_il)
        <hr>
        <p class="mb-0">Risposta del {{ $richiesta->chiusa_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($richiesta->gestitaDa) di {{ $richiesta->gestitaDa->nome_completo }}@endif: <strong>{{ $nomiEsiti[$richiesta->esito] ?? $richiesta->esito }}</strong>@if ($richiesta->verbale) · {{ $richiesta->verbale->titolo }}, fino al {{ $richiesta->copia_scade_il?->timezone('Europe/Rome')->format('d/m/Y H:i') }}@endif</p>
    @endif
</div></div>

@can('update', $richiesta)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">{{ $richiesta->chiusa_il ? 'Cambia la risposta' : 'Rispondi' }}</h2>
    <form method="POST" action="{{ route('consultazioni.update', $richiesta) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="letta_il" value="{{ $richiesta->updated_at?->getTimestamp() }}">
        <div class="mb-3">
            <label class="form-label" for="esito">Risposta *</label>
            <select class="form-select" id="esito" name="esito" required>
                @foreach ($esiti as $codice => $nome)<option value="{{ $codice }}" @selected(old('esito', $richiesta->esito) === $codice)>{{ $nome }}</option>@endforeach
            </select>
        </div>
        <div class="mb-3" data-per-esito="appuntamento">
            <label class="form-label" for="appuntamento_il">Data e ora</label>
            <input type="datetime-local" class="form-control" id="appuntamento_il" name="appuntamento_il" value="{{ old('appuntamento_il', $richiesta->appuntamento_il?->format('Y-m-d\TH:i')) }}">
        </div>
        @isset($esiti['copia'])
        <div class="row g-3 mb-3" data-per-esito="copia">
            <div class="col-md-8">
                <label class="form-label" for="verbale_id">Verbale</label>
                <select class="form-select" id="verbale_id" name="verbale_id">
                    <option value="">Scegli…</option>
                    @foreach ($verbali as $v)<option value="{{ $v->id }}" @selected(old('verbale_id', $richiesta->verbale_id) === $v->id)>{{ $v->data_riunione->format('d/m/Y') }} — {{ $v->titolo }}</option>@endforeach
                </select>
                <div class="form-text">Solo verbali approvati. Prima di darne una copia controlla che non ci siano dati riservati di altre persone.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="giorni">Valida per giorni</label>
                <input type="number" class="form-control" id="giorni" name="giorni" min="1" max="60" value="{{ old('giorni', $giorniCopia) }}">
            </div>
        </div>
        @endisset
        <div class="mb-3">
            <label class="form-label" for="risposta">Messaggio per chi ha chiesto</label>
            <textarea class="form-control" id="risposta" name="risposta" rows="4" maxlength="3000">{{ old('risposta', $richiesta->risposta) }}</textarea>
            <div class="form-text">Se rispondi di no il motivo è obbligatorio.</div>
        </div>
        <button type="submit" class="btn btn-primary">Salva e avvisa</button>
    </form>
</div></div>
@endcan
@endsection

@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        const esito = document.getElementById('esito');
        if (!esito) { return; }
        const mostra = function () {
            document.querySelectorAll('[data-per-esito]').forEach(function (campi) {
                campi.classList.toggle('d-none', campi.dataset.perEsito !== esito.value);
            });
        };
        esito.addEventListener('change', mostra);
        mostra();
    });
</script>
@endpush
