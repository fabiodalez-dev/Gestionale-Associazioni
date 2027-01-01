@extends('layouts.app')

@section('title', 'Protocollo')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Protocollo</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('protocollo.pdf', ['anno' => $anno]) }}" class="btn btn-outline-primary">PDF del {{ $anno }}</a></div>
</div>
@can('create', \App\Models\RegistrazioneProtocollo::class)
@php($predefiniti = $rispondi ? ['verso' => $rispondi->verso === 'entrata' ? 'uscita' : 'entrata', 'mezzo' => $rispondi->mezzo, 'corrispondente' => $rispondi->corrispondente, 'precedente' => $rispondi->numero_completo, 'progetto_id' => $rispondi->progetto_id] : ($segnalazione ? ['verso' => 'uscita', 'progetto_id' => $segnalazione->progetto_id, 'oggetto' => mb_substr($segnalazione->modulo->titolo, 0, 230).' del '.$segnalazione->created_at?->timezone('Europe/Rome')->format('d/m/Y')] : []))
<div class="card mb-4" id="nuova"><div class="card-body">
    <h2 class="h5">Nuova registrazione</h2>
    <form method="POST" action="{{ route('protocollo.store') }}" enctype="multipart/form-data" id="formProtocollo" data-leggi="{{ route('protocollo.leggi-email') }}">
        @csrf
        @if ($segnalazione)
            <input type="hidden" name="risposta_modulo_id" value="{{ $segnalazione->id }}">
            <div class="alert alert-info py-2">Da una segnalazione del modulo «{{ $segnalazione->modulo->titolo }}». Qui non arriva niente di chi l'ha mandata: scrivi tu il destinatario, e non mettere il suo nome.</div>
        @endif
        @error('risposta_modulo_id')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
        <div class="row g-2">
            <div class="col-12"><label class="form-label" for="documento">Documento</label>
                <div class="d-flex flex-wrap gap-2"><input type="file" class="form-control w-auto flex-grow-1 @error('documento') is-invalid @enderror" id="documento" name="documento"><button type="button" class="btn btn-outline-primary" id="leggiEmail" hidden>Compila dalla PEC</button></div>
                <div class="form-text">Facoltativo, fino a 20 MB. Di una PEC o di un'email salvata come <code>.eml</code> si possono leggere mittente, data e oggetto.</div>
                <div id="esitoEmail" class="small mt-1" role="status"></div>
                @error('documento')<div class="text-danger small">{{ $message }}</div>@enderror</div>
            <div class="col-6 col-md-3"><label class="form-label" for="verso">Verso</label><select class="form-select" id="verso" name="verso">@foreach (\App\Models\RegistrazioneProtocollo::VERSI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('verso', $predefiniti['verso'] ?? '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-6 col-md-3"><label class="form-label" for="mezzo">Mezzo</label><select class="form-select" id="mezzo" name="mezzo">@foreach (\App\Models\RegistrazioneProtocollo::MEZZI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('mezzo', $predefiniti['mezzo'] ?? '') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="data">Data del documento *</label><input type="date" class="form-control" id="data" name="data" value="{{ old('data', \App\Support\OraItaliana::adesso()->toDateString()) }}" required></div>
            <div class="col-md-3"><label class="form-label" for="riferimento">Loro protocollo</label><input type="text" class="form-control" id="riferimento" name="riferimento" value="{{ old('riferimento') }}" maxlength="100"></div>
            <div class="col-md-5"><label class="form-label" for="corrispondente">Mittente o destinatario *</label><input type="text" class="form-control" id="corrispondente" name="corrispondente" value="{{ old('corrispondente', $predefiniti['corrispondente'] ?? '') }}" required maxlength="200"></div>
            <div class="col-md-7"><label class="form-label" for="oggetto">Oggetto *</label><input type="text" class="form-control" id="oggetto" name="oggetto" value="{{ old('oggetto', $predefiniti['oggetto'] ?? '') }}" required maxlength="255"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="precedente">Risponde al n.</label><input type="text" class="form-control @error('precedente') is-invalid @enderror" id="precedente" name="precedente" value="{{ old('precedente', $predefiniti['precedente'] ?? '') }}" maxlength="20" placeholder="0012/{{ \App\Support\OraItaliana::oggi()->year }}">@error('precedente')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-6 col-md-3"><label class="form-label" for="scadenza_il">Risposta entro il</label><input type="date" class="form-control" id="scadenza_il" name="scadenza_il" value="{{ old('scadenza_il') }}"><button type="button" class="btn btn-link btn-sm p-0" id="trentaGiorni" hidden>30 giorni dalla data</button></div>
            @if ($progetti->isNotEmpty())
                <div class="col-md-3"><label class="form-label" for="progetto_id">Progetto</label><select class="form-select" id="progetto_id" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected(old('progetto_id', $predefiniti['progetto_id'] ?? '') === $p->id)>{{ $p->nome }}</option>@endforeach</select></div>
            @endif
            <div class="col-md-3"><label class="form-label" for="identificativo_messaggio">Identificativo del messaggio</label><input type="text" class="form-control @error('identificativo_messaggio') is-invalid @enderror" id="identificativo_messaggio" name="identificativo_messaggio" value="{{ old('identificativo_messaggio') }}" maxlength="255">@error('identificativo_messaggio')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Assegna numero</button></div>
        </div>
    </form>
</div></div>
@endcan
<form method="GET" class="row g-2 mb-3">
    <div class="col-auto"><label class="visually-hidden" for="anno">Anno</label><select class="form-select" id="anno" name="anno" data-invio-automatico>@foreach (range(\App\Support\OraItaliana::oggi()->year, \App\Support\OraItaliana::oggi()->year - 10) as $a)<option value="{{ $a }}" @selected($a === $anno)>{{ $a }}</option>@endforeach</select></div>
    <div class="col-auto"><label class="visually-hidden" for="cerca">Cerca</label><input type="search" class="form-control" id="cerca" name="cerca" value="{{ $cerca }}" placeholder="Numero, oggetto o corrispondente"></div>
    @if ($progetti->isNotEmpty())
        <div class="col-auto"><label class="visually-hidden" for="progetto">Progetto</label><select class="form-select" id="progetto" name="progetto" data-invio-automatico><option value="">Tutti i progetti</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected($progetto?->id === $p->id)>{{ $p->nome }}</option>@endforeach</select></div>
    @endif
    <div class="col-auto"><button type="submit" class="btn btn-outline-secondary">Cerca</button></div>
    @if ($termini)
        <div class="col-auto"><a href="{{ route('protocollo.index') }}" class="btn btn-link">Tutte le registrazioni</a></div>
    @elseif ($aperti > 0)
        <div class="col-auto"><a href="{{ route('protocollo.index', ['termini' => 1]) }}" class="btn btn-outline-warning">Da riscontrare ({{ $aperti }})</a></div>
    @endif
</form>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>N.</th><th>Data</th><th>Verso</th><th>Corrispondente</th><th>Oggetto</th><th></th></tr></thead>
    <tbody>
        @forelse ($registrazioni as $r)
            <tr @class(['text-decoration-line-through text-muted' => $r->annullata_il])><td class="text-nowrap">{{ $r->numero_completo }}</td><td>{{ $r->data->format('d/m/Y') }}</td><td>{{ \App\Models\RegistrazioneProtocollo::VERSI[$r->verso] ?? '' }}, {{ \App\Models\RegistrazioneProtocollo::MEZZI[$r->mezzo] ?? '' }}</td><td>{{ $r->corrispondente }}</td><td>{{ $r->oggetto }}@if ($r->riferimento)<div class="small text-muted">rif. {{ $r->riferimento }}</div>@endif @if ($r->annullata_il)<div class="small">Annullata: {{ $r->motivo_annullo }}</div>@endif
                @if ($r->precedente)<div class="small">Risponde a <a href="{{ route('protocollo.index', ['cerca' => $r->precedente->numero_completo]) }}">{{ $r->precedente->numero_completo }}</a></div>@endif
                @if ($r->seguiti->isNotEmpty())<div class="small">Seguito da @foreach ($r->seguiti as $s)<a href="{{ route('protocollo.index', ['cerca' => $s->numero_completo]) }}" @class(['text-decoration-line-through' => $s->annullata_il])>{{ $s->numero_completo }}</a>{{ $loop->last ? '' : ', ' }}@endforeach</div>@endif
                @if ($r->progetto)<div class="small text-muted">{{ $r->progetto->nome }}</div>@endif
                @if ($r->isDaRiscontrare())<span @class(['badge', 'bg-danger' => $r->scadenza_il->lt(\App\Support\OraItaliana::giorno()), 'bg-warning text-dark' => ! $r->scadenza_il->lt(\App\Support\OraItaliana::giorno())])>{{ $r->scadenza_il->lt(\App\Support\OraItaliana::giorno()) ? 'In ritardo: risposta entro il' : 'Risposta entro il' }} {{ $r->scadenza_il->format('d/m/Y') }}</span>@endif</td>
                <td class="text-end"><a href="{{ route('allegati.index', ['protocollo', $r]) }}" class="btn btn-sm btn-outline-secondary mb-1">Documenti ({{ $r->media_count }})</a>
                    @if (! $r->annullata_il)@can('update', $r)<a href="{{ route('protocollo.index', ['rispondi' => $r->id]) }}#nuova" class="btn btn-sm btn-outline-secondary mb-1">Rispondi</a>
                    <details><summary class="small">Termine e collegamenti</summary><form method="POST" action="{{ route('protocollo.collega', $r) }}" class="text-start">@csrf @method('PUT')
                        <label class="form-label small mb-0" for="sc-{{ $r->id }}">Risposta entro il</label><input type="date" class="form-control form-control-sm" id="sc-{{ $r->id }}" name="scadenza_il" value="{{ $r->scadenza_il?->toDateString() }}">
                        <label class="form-label small mb-0" for="pr-{{ $r->id }}">Risponde al n.</label><input type="text" class="form-control form-control-sm" id="pr-{{ $r->id }}" name="precedente" value="{{ $r->precedente?->numero_completo }}" maxlength="20">
                        @if ($progetti->isNotEmpty())<label class="form-label small mb-0" for="pg-{{ $r->id }}">Progetto</label><select class="form-select form-select-sm" id="pg-{{ $r->id }}" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected($r->progetto_id === $p->id)>{{ $p->nome }}</option>@endforeach</select>@endif
                        <div class="form-check small my-1"><input type="checkbox" class="form-check-input" id="ev-{{ $r->id }}" name="evasa" value="1" @checked($r->evasa_il)><label class="form-check-label" for="ev-{{ $r->id }}">Non serve altro</label></div>
                        <button type="submit" class="btn btn-sm btn-outline-primary">Salva</button></form></details>
                    <details><summary class="small">Annulla</summary><form method="POST" action="{{ route('protocollo.annulla', $r) }}" class="d-flex gap-1">@csrf<input type="text" name="motivo_annullo" class="form-control form-control-sm" maxlength="255" required placeholder="Motivo" aria-label="Motivo dell'annullamento"><button type="submit" class="btn btn-sm btn-outline-danger">Annulla</button></form></details>@endcan @endif</td></tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted py-4">Nessuna registrazione.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $registrazioni->links() }}
@include('registro._registri-archiviati')
@can('impostazioni', \App\Models\RegistrazioneProtocollo::class)
<form method="POST" action="{{ route('protocollo.impostazioni') }}" class="d-flex flex-wrap align-items-center gap-3 mt-3">@csrf @method('PUT')
    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="promemoria" name="promemoria" value="1" @checked($promemoria)><label class="form-check-label" for="promemoria">Ricorda per email i termini di risposta, {{ \App\Services\Adempimenti\PromemoriaProtocollo::GIORNI }} giorni prima, a chi gestisce il protocollo</label></div>
    <button type="submit" class="btn btn-sm btn-outline-primary">Salva</button>
</form>
@endcan
@endsection
@can('create', \App\Models\RegistrazioneProtocollo::class)
@push('scripts')
<script @cspNonce>
(function () {
    // Il file resta nel modulo: qui si leggono solo i dati, il numero si assegna dopo
    var form = document.getElementById('formProtocollo');
    var file = document.getElementById('documento');
    var leggi = document.getElementById('leggiEmail');
    var esito = document.getElementById('esitoEmail');
    var trenta = document.getElementById('trentaGiorni');

    file.addEventListener('change', function () {
        leggi.hidden = !(file.files[0] && /\.eml$/i.test(file.files[0].name));
        esito.textContent = '';
    });

    leggi.addEventListener('click', function () {
        var dati = new FormData();
        dati.append('documento', file.files[0]);
        leggi.disabled = true;
        esito.className = 'small mt-1';
        esito.textContent = 'Lettura in corso…';
        fetch(form.dataset.leggi, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value },
            credentials: 'same-origin',
            body: dati
        }).then(function (r) {
            return r.json().then(function (json) {
                if (!r.ok) throw new Error(json.message || '');
                Object.keys(json.campi).forEach(function (nome) {
                    if (json.campi[nome] !== null) form.elements[nome].value = json.campi[nome];
                });
                esito.classList.add('text-warning-emphasis');
                esito.textContent = json.avvisi.join(' ');
            });
        }).catch(function (errore) {
            esito.classList.add('text-danger');
            esito.textContent = errore.message || 'Il file non si riesce a leggere: compila i campi a mano.';
        }).finally(function () { leggi.disabled = false; });
    });

    trenta.hidden = false;
    trenta.addEventListener('click', function () {
        var giorno = new Date((form.elements.data.value || new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Rome' })) + 'T12:00:00Z');
        giorno.setUTCDate(giorno.getUTCDate() + 30);
        form.elements.scadenza_il.value = giorno.toISOString().slice(0, 10);
    });
})();
</script>
@endpush
@endcan
