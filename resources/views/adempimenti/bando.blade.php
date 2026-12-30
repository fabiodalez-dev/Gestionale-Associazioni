@extends('layouts.app')

@section('title', $bando->titolo)

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
    $totale = array_sum(array_column($voci, 'speso'));
    $righe = old('voci', $bando->voci ?? []);
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $bando->titolo }}</h1><p class="text-muted mb-0">{{ $bando->ente }}@if ($bando->url), <a href="{{ $bando->url }}" rel="noopener noreferrer" target="_blank">pagina del bando</a>@endif</p></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('bandi.index') }}" class="btn btn-outline-secondary">Tutti i bandi</a>@if ($economia)<a href="{{ route('bandi.pdf', $bando) }}" class="btn btn-outline-primary">Rendiconto PDF</a><a href="{{ route('bandi.fascicolo', $bando) }}" class="btn btn-primary">Fascicolo con i giustificativi</a>@endif</div>
</div>
@if ($bando->importo_assegnato !== null)
    <p>Assegnati {{ $euro($bando->importo_assegnato) }}, rendicontati {{ $euro($totale) }}. @if ($bando->rendiconto_entro && ! $bando->rendicontato_il)Rendiconto entro il <strong>{{ $bando->rendiconto_entro->format('d/m/Y') }}</strong>.@endif</p>
@endif
@if (($volontari['valore'] ?? 0) > 0)<p data-volontari>Lavoro dei volontari sul progetto nel periodo ammesso: {{ rtrim(rtrim(number_format($volontari['ore'], 2, ',', '.'), '0'), ',') }} ore di iscritti nel registro, per un valore di {{ $euro($volontari['valore']) }}. Prima di usarlo come cofinanziamento guarda se il bando lo ammette.</p>@endif
@include('volontari-turni.valore._mancanti', ['mancanti' => $volontari['senza_tariffa'] ?? 0, 'dal' => $bando->spese_dal?->toDateString(), 'al' => $bando->spese_al?->toDateString()])
@if ($avvisi !== [])
    <div class="alert alert-warning"><ul class="mb-0">@foreach ($avvisi as $avviso)<li>{{ $avviso }}</li>@endforeach</ul></div>
@endif
@if ($senzaGiustificativo->isNotEmpty())
    <div class="alert alert-warning"><strong>{{ $senzaGiustificativo->count() === 1 ? 'Una spesa rendicontata non ha' : $senzaGiustificativo->count().' spese rendicontate non hanno' }} un giustificativo.</strong> Carica fattura o ricevuta in prima nota prima di mandare il rendiconto.
        <ul class="mb-0">@foreach ($senzaGiustificativo as $m)<li><a href="{{ route('allegati.index', ['movimenti', $m]) }}" class="alert-link">{{ $m->data->format('d/m/Y') }}, {{ $m->descrizione ?: 'senza descrizione' }}</a></li>@endforeach</ul></div>
@endif
@if ($voci !== [])
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Voci di spesa</h2>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Voce</th><th class="text-end">Previsto</th><th class="text-end">Speso</th><th class="text-end">Resta</th></tr></thead>
    <tbody>
        @foreach ($voci as $riga)
            <tr><td>{{ $riga['voce'] }}</td><td class="text-end text-nowrap">{{ $euro($riga['previsto']) }}</td><td class="text-end text-nowrap">{{ $euro($riga['speso']) }}</td><td @class(['text-end text-nowrap', 'text-danger' => $riga['speso'] > $riga['previsto']])>{{ $euro($riga['previsto'] - $riga['speso']) }}</td></tr>
        @endforeach
    </tbody>
</table></div>
@if ($economia)
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Data</th><th>Spesa</th><th>Voce</th><th class="text-end">Importo</th><th></th></tr></thead>
    <tbody>
        @forelse ($spese as $spesa)
            <tr><td>{{ $spesa->movimento?->data->format('d/m/Y') }}</td><td>{{ $spesa->movimento?->descrizione }}</td><td>{{ $spesa->voce }}</td><td class="text-end text-nowrap">{{ $euro($spesa->importo) }}</td><td class="text-end">@can('update', $bando)<form method="POST" action="{{ route('bandi.spese.destroy', [$bando, $spesa]) }}" class="d-inline" data-conferma="Togliere la spesa dal rendiconto?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Togli</button></form>@endcan</td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessuna spesa rendicontata.</td></tr>
        @endforelse
    </tbody>
</table></div>
    @can('update', $bando)
        @if ($candidati->isNotEmpty() && ($bando->voci ?? []) !== [])
            <form method="POST" action="{{ route('bandi.spese.store', $bando) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-6"><label class="form-label" for="movimento_id">Uscita di prima nota</label><select class="form-select" id="movimento_id" name="movimento_id" required>@foreach ($candidati as $riga)<option value="{{ $riga['movimento']->id }}">{{ $riga['movimento']->data->format('d/m/Y') }}, {{ $riga['movimento']->descrizione }}, restano {{ $euro($riga['residuo']) }}</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label" for="voce">Voce</label><select class="form-select" id="voce" name="voce" required>@foreach ($bando->voci as $voce)<option>{{ $voce['nome'] }}</option>@endforeach</select></div>
                <div class="col-8 col-md-2"><label class="form-label" for="importo">Importo</label><input type="number" class="form-control" id="importo" name="importo" step="0.01" min="0.01" placeholder="Tutto"></div>
                <div class="col-4 col-md-1"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
            </form>
        @elseif (! $bando->spese_dal)
            <p class="text-muted mb-0">Scrivi il periodo delle spese ammesse per collegare la prima nota.</p>
        @endif
    @endcan
    @endif
</div></div>
@endif
@can('update', $bando)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati del bando</h2>
    <form method="POST" action="{{ route('bandi.update', $bando) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="titolo">Titolo *</label><input type="text" class="form-control" id="titolo" name="titolo" value="{{ old('titolo', $bando?->titolo) }}" required maxlength="200"></div>
            <div class="col-md-6"><label class="form-label" for="ente">Ente che lo pubblica *</label><input type="text" class="form-control" id="ente" name="ente" value="{{ old('ente', $bando?->ente) }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="url">Pagina del bando</label><input type="url" class="form-control" id="url" name="url" value="{{ old('url', $bando?->url) }}" maxlength="500"></div>
            <div class="col-md-3"><label class="form-label" for="stato">Stato</label><select class="form-select" id="stato" name="stato">@foreach (\App\Models\Bando::STATI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('stato', $bando?->stato ?? 'da_valutare') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="scade_il">Domanda entro il</label><input type="date" class="form-control" id="scade_il" name="scade_il" value="{{ old('scade_il', $bando?->scade_il?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="importo_richiesto">Importo richiesto (€)</label><input type="number" class="form-control" id="importo_richiesto" name="importo_richiesto" value="{{ old('importo_richiesto', $bando?->importo_richiesto) }}" step="0.01" min="0"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="importo_assegnato">Importo assegnato (€)</label><input type="number" class="form-control" id="importo_assegnato" name="importo_assegnato" value="{{ old('importo_assegnato', $bando?->importo_assegnato) }}" step="0.01" min="0"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="spese_dal">Spese ammesse dal</label><input type="date" class="form-control" id="spese_dal" name="spese_dal" value="{{ old('spese_dal', $bando?->spese_dal?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="spese_al">Spese ammesse al</label><input type="date" class="form-control" id="spese_al" name="spese_al" value="{{ old('spese_al', $bando?->spese_al?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="rendiconto_entro">Rendiconto entro il</label><input type="date" class="form-control" id="rendiconto_entro" name="rendiconto_entro" value="{{ old('rendiconto_entro', $bando?->rendiconto_entro?->toDateString()) }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="rendicontato_il">Rendicontato il</label><input type="date" class="form-control" id="rendicontato_il" name="rendicontato_il" value="{{ old('rendicontato_il', $bando?->rendicontato_il?->toDateString()) }}"></div>
            <div class="col-md-6"><label class="form-label" for="progetto_id">Progetto</label><select class="form-select" id="progetto_id" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $progetto)<option value="{{ $progetto->id }}" @selected(old('progetto_id', $bando->progetto_id) === $progetto->id)>{{ $progetto->nome }}</option>@endforeach</select></div>
            <fieldset class="col-12"><legend class="h6">Preventivo approvato</legend>
                @for ($i = 0; $i < min(30, count($righe) + 3); $i++)
                    <div class="row g-2 mb-1"><div class="col-8"><input type="text" class="form-control" name="voci[{{ $i }}][nome]" maxlength="100" value="{{ $righe[$i]['nome'] ?? '' }}" placeholder="Voce" aria-label="Voce {{ $i + 1 }}"></div><div class="col-4"><input type="number" class="form-control" name="voci[{{ $i }}][importo]" step="0.01" min="0" value="{{ $righe[$i]['importo'] ?? '' }}" placeholder="€" aria-label="Importo della voce {{ $i + 1 }}"></div></div>
                @endfor
                <div class="form-text">Salva per avere altre righe.</div></fieldset>
            <div class="col-12"><label class="form-label" for="note">Note</label><textarea class="form-control" id="note" name="note" rows="3" maxlength="5000">{{ old('note', $bando?->note) }}</textarea></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
@endcan
@include('allegati._elenco', ['tipo' => 'bandi', 'modello' => $bando])
<div class="d-flex gap-2 mt-2">
    @can('update', $bando)<a href="{{ route('allegati.index', ['bandi', $bando]) }}" class="btn btn-sm btn-outline-secondary">Aggiungi allegati</a>@endcan
    @can('delete', $bando)<form method="POST" action="{{ route('bandi.destroy', $bando) }}" class="d-inline" data-conferma="Eliminare il bando? I movimenti restano in prima nota.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
</div>
@endsection
