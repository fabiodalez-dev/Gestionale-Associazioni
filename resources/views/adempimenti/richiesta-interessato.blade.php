@extends('layouts.app')

@section('title', 'Richiesta sui dati')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Richiesta di {{ $richiesta->richiedente }}</h1><div class="text-muted">Da chiudere entro il {{ $richiesta->termine()->format('d/m/Y') }}</div></div>
    <div class="d-flex flex-wrap gap-2">
        @if ($richiesta->socio !== null)
            @can('esportaDatiPersonali', $richiesta->socio) <a href="{{ route('soci.dati-personali', $richiesta->socio) }}" class="btn btn-outline-primary">Scarica i dati</a> @endcan
            @can('view', $richiesta->socio) <a href="{{ route('soci.show', $richiesta->socio) }}" class="btn btn-outline-primary">Scheda del socio</a> @endcan
        @endif
        <a href="{{ route('privacy-registri.richieste') }}" class="btn btn-outline-secondary">Torna alle richieste</a>
    </div>
</div>
<div class="card mb-4"><div class="card-body">
    <p class="text-muted">Prima di rispondere accertati di chi hai davanti. Per una cancellazione ricorda che ciò che serve per legge, come ricevute e libro soci, si può tenere: scrivilo nella risposta.</p>
    <form method="POST" action="{{ route('privacy-registri.richieste.update', $richiesta) }}">
        @csrf
        @method('PUT')
        @include('adempimenti._richiesta-interessato', ['r' => $richiesta])
        <h2 class="h5 mt-4">Proroga</h2>
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="prorogata_il">Avviso inviato il</label><input type="date" class="form-control" id="prorogata_il" name="prorogata_il" value="{{ old('prorogata_il', $richiesta->prorogata_il?->format('Y-m-d')) }}"></div>
            <div class="col-md-6"><label class="form-label" for="proroga_motivo">Motivo comunicato</label><input type="text" class="form-control" id="proroga_motivo" name="proroga_motivo" value="{{ old('proroga_motivo', $richiesta->proroga_motivo) }}" maxlength="1000"></div>
        </div>
        <h2 class="h5 mt-4">Risposta</h2>
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="chiusa_il">Risposto il</label><input type="date" class="form-control" id="chiusa_il" name="chiusa_il" value="{{ old('chiusa_il', \App\Support\OraItaliana::di($richiesta->chiusa_il)?->format('Y-m-d')) }}"></div>
            <div class="col-md-6"><label class="form-label" for="esito">Esito</label><select class="form-select" id="esito" name="esito"><option value="">Ancora aperta</option>@foreach (\App\Models\RichiestaInteressato::ESITI as $codice => $nome)<option value="{{ $codice }}" @selected(old('esito', $richiesta->esito) === $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-12"><label class="form-label" for="risposta">Cosa hai risposto</label><textarea class="form-control" id="risposta" name="risposta" rows="4" maxlength="5000">{{ old('risposta', $richiesta->risposta) }}</textarea></div>
            @if ($richiesta->tipo === 'limitazione')
                <div class="col-md-6"><label class="form-label" for="limitazione_finita_il">Limitazione finita il</label><input type="date" class="form-control" id="limitazione_finita_il" name="limitazione_finita_il" value="{{ old('limitazione_finita_il', $richiesta->limitazione_finita_il?->format('Y-m-d')) }}" aria-describedby="aiuto-limitazione"><div class="form-text" id="aiuto-limitazione">Se l'hai accolta, i dati del socio non si cancellano finché questa data è vuota. Prima di toglierla avvisa chi l'ha chiesta.</div></div>
            @endif
        </div>
        <button type="submit" class="btn btn-primary mt-3">Salva</button>
    </form>
    <form method="POST" action="{{ route('privacy-registri.richieste.destroy', $richiesta) }}" class="mt-3" data-conferma="Eliminare la richiesta dal registro?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina dal registro</button></form>
</div></div>
@endsection
