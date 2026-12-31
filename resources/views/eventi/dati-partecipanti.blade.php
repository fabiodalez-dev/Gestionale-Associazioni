@extends('layouts.app')

@section('title', 'Dati dei partecipanti: '.$evento->titolo)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom d-flex justify-content-between flex-wrap align-items-center gap-2">
    <div>
        <a href="{{ route('eventi.index') }}" class="small">Eventi</a>
        <h1 class="h2"><i class="bi bi-person-vcard me-2"></i>Dati dei partecipanti: {{ $evento->titolo }}</h1>
        <p class="text-muted mb-0">{{ $evento->data_evento->format('d/m/Y H:i') }}. Per uscite, gite e laboratori: che cosa chiedere a chi prenota dal sito, prima di confermare.</p>
    </div>
    @if ($altreDate > 0 && $evento->chiedeDati())
        <form method="POST" action="{{ route('eventi.dati-partecipanti.copia', $evento) }}">@csrf<button type="submit" class="btn btn-outline-primary">Copia sulle altre date della serie ({{ $altreDate }})</button></form>
    @endif
</div>

@if ($documentoPerso)
    <div class="alert alert-danger">Il file del documento da leggere non c'è più: finché non ne scegli un altro, da qui non si può prenotare. Caricalo di nuovo da <a href="{{ route('eventi.galleria.index', $evento) }}" class="alert-link">Foto e documenti</a> e sceglilo qui sotto.</div>
@endif
<form method="POST" action="{{ route('eventi.dati-partecipanti.update', $evento) }}" class="card mb-4">
    @csrf @method('PUT')
    <div class="card-body">
        <fieldset class="mb-3">
            <legend class="fs-6 fw-semibold">Per ogni posto prenotato</legend>
            <div class="form-check"><input type="hidden" name="raccogli" value="0"><input type="checkbox" class="form-check-input" id="raccogli" name="raccogli" value="1" @checked(old('raccogli', $chiede['raccogli']))><label class="form-check-label" for="raccogli">Nome e cognome</label></div>
            <div class="form-check ms-4"><input type="hidden" name="codice_fiscale" value="0"><input type="checkbox" class="form-check-input" id="codice_fiscale" name="codice_fiscale" value="1" @checked(old('codice_fiscale', $chiede['codice_fiscale']))><label class="form-check-label" for="codice_fiscale">Codice fiscale</label></div>
            <div class="form-check ms-4"><input type="hidden" name="data_nascita" value="0"><input type="checkbox" class="form-check-input" id="data_nascita" name="data_nascita" value="1" @checked(old('data_nascita', $chiede['data_nascita']))><label class="form-check-label" for="data_nascita">Data di nascita</label></div>
            <div class="form-check ms-4"><input type="hidden" name="contatto_emergenza" value="0"><input type="checkbox" class="form-check-input" id="contatto_emergenza" name="contatto_emergenza" value="1" aria-describedby="aiuto-emergenza" @checked(old('contatto_emergenza', $chiede['contatto_emergenza']))><label class="form-check-label" for="contatto_emergenza">Contatto di emergenza</label>
                <div class="form-text" id="aiuto-emergenza">Nome e telefono di una persona da avvisare se succede qualcosa. Chi prenota può lasciarlo vuoto. È qui e nel foglio per l'accompagnatore, non nel file CSV, e si cancella da solo {{ \App\Console\Commands\ContattiEmergenzaPulisci::GIORNI_DOPO }} giorni dopo l'evento.</div></div>
            <div class="form-text">Queste voci valgono solo insieme a nome e cognome. Chiedi solo ciò che serve davvero, per esempio all'assicurazione.</div>
        </fieldset>
        <fieldset class="mb-3">
            <legend class="fs-6 fw-semibold">Per la prenotazione</legend>
            <div class="form-check"><input type="hidden" name="telefono" value="0"><input type="checkbox" class="form-check-input" id="telefono" name="telefono" value="1" @checked(old('telefono', $chiede['telefono']))><label class="form-check-label" for="telefono">Un telefono di riferimento</label></div>
        </fieldset>
        <div class="mb-3">
            <label for="presa_visione" class="form-label fw-semibold">Che cosa deve confermare chi prenota</label>
            <textarea class="form-control @error('presa_visione') is-invalid @enderror" id="presa_visione" name="presa_visione" rows="4" maxlength="2000" aria-describedby="aiuto-presa">{{ old('presa_visione', $chiede['presa_visione']) }}</textarea>
            @error('presa_visione')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text" id="aiuto-presa">Per esempio: «Ho letto il regolamento e porterò scarponi, acqua e giacca a vento». Diventa una casella obbligatoria; con la prenotazione restano il testo, il giorno e l'ora. Vuoto: nessuna casella.</div>
        </div>
        <div class="mb-3">
            <label for="documento_id" class="form-label fw-semibold">Documento da leggere</label>
            <select class="form-select @error('documento_id') is-invalid @enderror" id="documento_id" name="documento_id">
                <option value="">Nessuno</option>
                @foreach ($documenti as $documento)
                    <option value="{{ $documento->id }}" @selected((int) old('documento_id', $chiede['documento_id']) === $documento->id)>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($documento) }}</option>
                @endforeach
            </select>
            @error('documento_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">I PDF si caricano da <a href="{{ route('eventi.galleria.index', $evento) }}">Foto e documenti</a>.</div>
        </div>
        <button type="submit" class="btn btn-primary">Salva</button>
    </div>
</form>

<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 mb-2">
    <h2 class="h5 mb-0">Chi partecipa</h2>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <form method="GET" action="{{ route('eventi.dati-partecipanti.foglio', $evento) }}" class="d-flex flex-wrap align-items-center gap-2">
            <div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="con_cf" name="con_cf" value="1"><label class="form-check-label small" for="con_cf">con il codice fiscale</label></div>
            @if ($conAuto)<div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="con_auto" name="con_auto" value="1"><label class="form-check-label small" for="con_auto">con i passaggi in auto</label></div>@endif
            <button type="submit" class="btn btn-outline-primary"><i class="bi bi-printer me-1"></i>Foglio per l'accompagnatore</button>
        </form>
        @if ($conAuto)<a href="{{ route('passaggi.index') }}" class="btn btn-outline-secondary"><i class="bi bi-car-front me-1"></i>Passaggi in auto</a>@endif
        @if ($prenotazioni->isNotEmpty() || array_sum($posizioni ?? []) > 0)
            <a href="{{ route('eventi.dati-partecipanti.export', $evento) }}" class="btn btn-outline-primary"><i class="bi bi-download me-1"></i>Esporta CSV</a>
        @endif
    </div>
</div>
@if (array_sum($posizioni ?? []) > 0)
    <p class="mb-1">{{ collect($posizioni)->map(fn ($n, $nome) => $nome.': '.$n)->join(' · ') }}</p>
    <p class="text-muted small">Fra confermati e acconti, fino all'ultimo giorno dell'evento. Chi è «da verificare» non ha i dati per riconoscerlo.</p>
@endif
<p class="text-muted small">Senza le prenotazioni annullate o scadute; chi ha prenotato prima della scelta qui sopra non ha dati. @if ($mesi)Questi dati si possono cancellare {{ $mesi }} mesi dopo l'evento, da «Conservazione dei dati».@endif</p>
<div class="card"><div class="table-responsive">
    <table class="table align-middle mb-0">
        <thead class="table-light"><tr><th>Prenotazione</th><th>Partecipanti</th><th>Telefono</th><th>Presa visione</th></tr></thead>
        <tbody>
            @forelse ($prenotazioni as $prenotazione)
                <tr>
                    <td>{{ $prenotazione->codice }}<div class="small text-muted">{{ str_replace('_', ' ', $prenotazione->stato) }}, {{ $prenotazione->posti }} {{ $prenotazione->posti === 1 ? 'posto' : 'posti' }}</div></td>
                    <td>
                        @forelse ($prenotazione->partecipanti as $partecipante)
                            <div>{{ $partecipante->cognome }} {{ $partecipante->nome }}<span class="small text-muted">{{ collect([$partecipante->codice_fiscale, $partecipante->data_nascita?->format('d/m/Y'), $partecipante->tariffa])->filter()->map(fn ($v) => ', '.$v)->implode('') }}</span>@if ($partecipante->contattoEmergenza() !== null)<div class="small"><i class="bi bi-telephone-plus me-1" aria-hidden="true"></i>In emergenza: {{ $partecipante->contattoEmergenza() }}</div>@endif</div>
                        @empty
                            <span class="text-muted">Nessun dato</span>
                        @endforelse
                    </td>
                    <td>{{ $prenotazione->telefono ?? '—' }}</td>
                    <td>{{ $prenotazione->presaVisioneIl() ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-muted text-center py-4">Ancora nessuna prenotazione.</td></tr>
            @endforelse
        </tbody>
    </table>
</div></div>
<div class="mt-3">{{ $prenotazioni->links() }}</div>
@endsection
