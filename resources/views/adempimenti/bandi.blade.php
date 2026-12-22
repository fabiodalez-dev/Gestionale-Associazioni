@extends('layouts.app')

@section('title', 'Bandi e contributi')

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Bandi e contributi</h1></div>
    
</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Bando</th><th>Domanda entro</th><th>Stato</th><th class="text-end">Assegnato</th><th class="text-end">Speso</th></tr></thead>
    <tbody>
        @forelse ($bandi as $bando)
            <tr><td><a href="{{ route('bandi.show', $bando) }}">{{ $bando->titolo }}</a><div class="small text-muted">{{ $bando->ente }}</div></td><td>{{ $bando->scade_il?->format('d/m/Y') }}</td><td>{{ \App\Models\Bando::STATI[$bando->stato] ?? '' }}</td><td class="text-end text-nowrap">{{ $bando->importo_assegnato !== null ? $euro($bando->importo_assegnato) : '' }}</td><td class="text-end text-nowrap">{{ $euro($bando->spese_sum_importo) }}</td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessun bando.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $bandi->links() }}
@can('create', \App\Models\Bando::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuovo bando</h2>
    <form method="POST" action="{{ route('bandi.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="titolo">Titolo *</label><input type="text" class="form-control" id="titolo" name="titolo" value="{{ old('titolo') }}" required maxlength="200"></div>
            <div class="col-md-6"><label class="form-label" for="ente">Ente che lo pubblica *</label><input type="text" class="form-control" id="ente" name="ente" value="{{ old('ente') }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="url">Pagina del bando</label><input type="url" class="form-control" id="url" name="url" value="{{ old('url') }}" maxlength="500"></div>
            <div class="col-md-3"><label class="form-label" for="stato">Stato</label><select class="form-select" id="stato" name="stato">@foreach (\App\Models\Bando::STATI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('stato', 'da_valutare') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="scade_il">Domanda entro il</label><input type="date" class="form-control" id="scade_il" name="scade_il" value="{{ old('scade_il') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="importo_richiesto">Importo richiesto (€)</label><input type="number" class="form-control" id="importo_richiesto" name="importo_richiesto" value="{{ old('importo_richiesto') }}" step="0.01" min="0"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="importo_assegnato">Importo assegnato (€)</label><input type="number" class="form-control" id="importo_assegnato" name="importo_assegnato" value="{{ old('importo_assegnato') }}" step="0.01" min="0"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="spese_dal">Spese ammesse dal</label><input type="date" class="form-control" id="spese_dal" name="spese_dal" value="{{ old('spese_dal') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="spese_al">Spese ammesse al</label><input type="date" class="form-control" id="spese_al" name="spese_al" value="{{ old('spese_al') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="rendiconto_entro">Rendiconto entro il</label><input type="date" class="form-control" id="rendiconto_entro" name="rendiconto_entro" value="{{ old('rendiconto_entro') }}"></div>
            <div class="col-6 col-md-3"><label class="form-label" for="rendicontato_il">Rendicontato il</label><input type="date" class="form-control" id="rendicontato_il" name="rendicontato_il" value="{{ old('rendicontato_il') }}"></div>
            <div class="col-md-6"><label class="form-label" for="progetto_id">Progetto</label><select class="form-select" id="progetto_id" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $progetto)<option value="{{ $progetto->id }}" @selected(old('progetto_id', null) === $progetto->id)>{{ $progetto->nome }}</option>@endforeach</select></div>
            <fieldset class="col-12"><legend class="h6">Preventivo approvato</legend>
                @php($righe = old('voci', []))
                @for ($i = 0; $i < min(30, count($righe) + 3); $i++)
                    <div class="row g-2 mb-1"><div class="col-8"><input type="text" class="form-control" name="voci[{{ $i }}][nome]" maxlength="100" value="{{ $righe[$i]['nome'] ?? '' }}" placeholder="Voce" aria-label="Voce {{ $i + 1 }}"></div><div class="col-4"><input type="number" class="form-control" name="voci[{{ $i }}][importo]" step="0.01" min="0" value="{{ $righe[$i]['importo'] ?? '' }}" placeholder="€" aria-label="Importo della voce {{ $i + 1 }}"></div></div>
                @endfor
                <div class="form-text">Salva per avere altre righe.</div></fieldset>
            <div class="col-12"><label class="form-label" for="note">Note</label><textarea class="form-control" id="note" name="note" rows="3" maxlength="5000">{{ old('note') }}</textarea></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
</div></div>
@endcan
@endsection
