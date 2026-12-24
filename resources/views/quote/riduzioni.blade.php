@extends('layouts.app')

@section('title', 'Riduzioni e codici sconto')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-percent me-2"></i>Riduzioni e codici sconto</h1>
    <a href="{{ route('quote.index') }}" class="btn btn-outline-secondary">Quote</a>
</div>
<p class="text-muted">Si applicano da sole quando nasce una quota: ammissione, apertura dell'anno, rinnovo, corsi. Se ne spettano più di una vale la più conveniente; quelle cumulabili si sommano. Le quote già create non cambiano.</p>

<div class="card mb-4"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Nome</th><th>Quando</th><th>Riduzione</th><th>Quote</th><th>Periodo</th><th></th></tr></thead>
    <tbody>
        @forelse ($riduzioni as $riduzione)
            <tr class="{{ $riduzione->attiva ? '' : 'text-muted' }}">
                <td>{{ $riduzione->nome }}@unless ($riduzione->attiva)<span class="badge text-bg-secondary ms-1">sospesa</span>@endunless</td>
                <td>{{ ucfirst($riduzione->condizione()) }}<div class="small text-muted">{{ \App\Models\RiduzioneQuota::AMBITI[$riduzione->ambito] }}{{ $riduzione->cumulabile ? ', cumulabile' : '' }}</div></td>
                <td>{{ $riduzione->valore() }}</td>
                <td>{{ $riduzione->quote_count }}</td>
                <td class="small">{{ $riduzione->dal ? 'dal '.$riduzione->dal->format('d/m/Y') : '' }} {{ $riduzione->al ? 'al '.$riduzione->al->format('d/m/Y') : '' }}</td>
                <td class="text-end text-nowrap">
                    @can('update', $riduzione)
                        <form method="POST" action="{{ route('quote.riduzioni.update', $riduzione) }}" class="d-inline">@csrf @method('PUT')<input type="hidden" name="attiva" value="{{ $riduzione->attiva ? 0 : 1 }}"><button type="submit" class="btn btn-sm btn-outline-secondary">{{ $riduzione->attiva ? 'Sospendi' : 'Riattiva' }}</button></form>
                        <form method="POST" action="{{ route('quote.riduzioni.destroy', $riduzione) }}" class="d-inline" data-conferma="Eliminare questa riduzione?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina {{ $riduzione->nome }}"><i class="bi bi-trash"></i></button></form>
                    @endcan
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Nessuna riduzione: ogni quota ha l'importo pieno.</td></tr>
        @endforelse
    </tbody>
</table></div></div>

@can('create', \App\Models\RiduzioneQuota::class)
<div class="card"><div class="card-header">Nuova riduzione</div>
    <form method="POST" action="{{ route('quote.riduzioni.store') }}" class="card-body row g-3">
        @csrf
        <div class="col-md-4"><label class="form-label" for="nome">Nome</label><input type="text" class="form-control" id="nome" name="nome" maxlength="100" required value="{{ old('nome') }}" placeholder="Secondo figlio"><div class="form-text">Lo legge anche chi paga.</div></div>
        <div class="col-md-4"><label class="form-label" for="tipo">Tipo</label><select class="form-select" id="tipo" name="tipo" required>@foreach (\App\Models\RiduzioneQuota::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected(old('tipo') === $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-md-4"><label class="form-label" for="ambito">Vale per</label><select class="form-select" id="ambito" name="ambito" required>@foreach (\App\Models\RiduzioneQuota::AMBITI as $codice => $nome)<option value="{{ $codice }}" @selected(old('ambito') === $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-md-3" data-tipo="nucleo"><label class="form-label" for="dal_membro">Dal familiare numero</label><input type="number" class="form-control" id="dal_membro" name="dal_membro" min="2" max="20" value="{{ old('dal_membro', 2) }}"><div class="form-text">Il primo è il capofamiglia, poi per data di iscrizione.</div></div>
        <div class="col-md-3" data-tipo="eta"><label class="form-label" for="eta_min">Da anni</label><input type="number" class="form-control" id="eta_min" name="eta_min" min="0" max="120" value="{{ old('eta_min') }}"></div>
        <div class="col-md-3" data-tipo="eta"><label class="form-label" for="eta_max">Fino ad anni</label><input type="number" class="form-control" id="eta_max" name="eta_max" min="0" max="120" value="{{ old('eta_max') }}"><div class="form-text">Compiuti all'inizio dell'anno della quota.</div></div>
        <div class="col-md-3" data-tipo="ingresso"><label class="form-label" for="dal_mese">Iscritti da</label><select class="form-select" id="dal_mese" name="dal_mese">@foreach (\App\Settings\AsdSettings::MESI as $numero => $mese)<option value="{{ $numero }}" @selected((int) old('dal_mese', 7) === $numero)>{{ $mese }}</option>@endforeach</select></div>
        <div class="col-md-3" data-tipo="codice"><label class="form-label" for="codice">Codice</label><input type="text" class="form-control text-uppercase" id="codice" name="codice" minlength="4" maxlength="30" value="{{ old('codice') }}"></div>
        <div class="col-md-3" data-tipo="codice"><label class="form-label" for="usi_massimi">Al massimo quante volte</label><input type="number" class="form-control" id="usi_massimi" name="usi_massimi" min="1" value="{{ old('usi_massimi') }}"></div>
        <div class="w-100 m-0"></div>
        <div class="col-6 col-md-2"><label class="form-label" for="percentuale">Percentuale</label><input type="number" step="0.01" min="0.01" max="99.99" class="form-control" id="percentuale" name="percentuale" value="{{ old('percentuale') }}"></div>
        <div class="col-6 col-md-2"><label class="form-label" for="importo">Oppure euro</label><input type="number" step="0.01" min="0.01" class="form-control" id="importo" name="importo" value="{{ old('importo') }}"></div>
        <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal</label><input type="date" class="form-control" id="dal" name="dal" value="{{ old('dal') }}"></div>
        <div class="col-6 col-md-3"><label class="form-label" for="al">Al</label><input type="date" class="form-control" id="al" name="al" value="{{ old('al') }}"></div>
        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="cumulabile" name="cumulabile" value="1" @checked(old('cumulabile'))><label class="form-check-label" for="cumulabile">Si somma alle altre cumulabili</label></div></div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
    </form>
</div>
@endcan
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    var tipo = document.getElementById('tipo');
    if (!tipo) return;
    function mostra() {
        document.querySelectorAll('[data-tipo]').forEach(function (campo) {
            var attivo = campo.dataset.tipo === tipo.value;
            campo.hidden = !attivo;
            campo.querySelectorAll('input, select').forEach(function (i) { i.disabled = !attivo; });
        });
    }
    tipo.addEventListener('change', mostra);
    mostra();
})();
</script>
@endpush
