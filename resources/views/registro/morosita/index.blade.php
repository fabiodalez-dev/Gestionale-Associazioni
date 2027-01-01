@extends('layouts.app')

@section('title', 'Morosità')

@php $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €'; @endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-hourglass-split me-2"></i>Morosità</h1>
    <p class="text-muted mb-0">Dal sollecito alla decadenza da socio, solo con una delibera del direttivo. Controlla che lo statuto la preveda e con quali termini.</p>
</div>

@if ($regole->attiva)
<form method="POST" action="{{ route('morosita.avvisa') }}" class="card mb-4">
    @csrf
    <div class="card-header">Da avvisare</div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th></th><th>Socio</th><th>Quota</th><th class="text-end">Importo</th><th>Scaduta il</th><th>Solleciti</th></tr></thead>
        <tbody>
            @forelse ($daAvvisare as $quota)
                <tr>
                    <td><input type="checkbox" class="form-check-input" name="quote[]" value="{{ $quota->id }}" aria-label="Scegli {{ $quota->socio?->nome_completo }}, quota {{ $quota->annoScritto() }}"></td>
                    <td><a href="{{ route('soci.show', $quota->socio_id) }}">{{ $quota->socio?->nome_completo }}</a></td><td>{{ $quota->annoScritto() }}</td><td class="text-end">{{ $euro($quota->importo) }}</td>
                    <td>{{ $quota->data_scadenza->format('d/m/Y') }}</td><td>{{ $solleciti[$quota->id]['conteggio'] ?? 0 }}, ultimo {{ ($solleciti[$quota->id]['ultimo'] ?? null)?->timezone('Europe/Rome')->format('d/m/Y') }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-4">Nessuna quota scaduta da più di {{ $regole->giorni_ritardo }} giorni e già sollecitata, per email o con una lettera di sollecito.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if ($gestisce && $daAvvisare->isNotEmpty())
        <div class="card-footer d-flex justify-content-between flex-wrap align-items-center gap-2"><span class="small text-muted">Il preavviso dà {{ $regole->giorni_termine }} giorni per pagare. Chi non riceve email trova posto in una lettera da stampare.</span><button type="submit" class="btn btn-primary">Manda il preavviso</button></div>
    @endif
</form>

@php $scadute = $avvisate->filter(fn ($q) => \App\Services\Registro\Morosita::termineScaduto($q)); @endphp
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center"><span>Con il preavviso</span>@if ($scadute->isNotEmpty())<a href="{{ route('morosita.bozza') }}" class="btn btn-sm btn-outline-secondary">Bozza di delibera (PDF)</a>@endif</div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th></th><th>Socio</th><th>Quota</th><th class="text-end">Importo</th><th>Preavviso</th><th>Termine</th><th></th></tr></thead>
        <tbody>
            @forelse ($avvisate as $quota)
                <tr>
                    <td>@if ($scadute->contains($quota))<input type="checkbox" class="form-check-input" name="quote[]" value="{{ $quota->id }}" form="delibera" aria-label="Scegli {{ $quota->socio?->nome_completo }}, quota {{ $quota->annoScritto() }}">@endif</td>
                    <td><a href="{{ route('soci.show', $quota->socio_id) }}">{{ $quota->socio?->nome_completo }}</a></td><td>{{ $quota->annoScritto() }}</td><td class="text-end">{{ $euro($quota->importo) }}</td>
                    <td>{{ $quota->preavviso_decadenza_il?->format('d/m/Y') }}</td><td>{{ $quota->preavviso_decadenza_entro?->format('d/m/Y') }}{{ $scadute->contains($quota) ? ', passato' : '' }}</td>
                    <td class="text-end">@if ($gestisce)<form method="POST" action="{{ route('morosita.ritira', $quota) }}" data-conferma="Ritirare il preavviso?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">Ritira</button></form>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-4">Nessun preavviso in corso.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if ($gestisce && $scadute->isNotEmpty())
        <form method="POST" action="{{ route('morosita.delibera') }}" id="delibera" class="card-body border-top row g-2 align-items-end" data-conferma="Registrare la decadenza dei soci scelti? Le loro tessere attive saranno annullate.">
            @csrf
            <div class="col-md-3"><label class="form-label" for="delibera_numero">Delibera numero</label><input type="text" class="form-control" id="delibera_numero" name="delibera_numero" maxlength="50" required value="{{ old('delibera_numero') }}"></div>
            <div class="col-md-3"><label class="form-label" for="delibera_data">Del</label><input type="date" class="form-control" id="delibera_data" name="delibera_data" required max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ old('delibera_data') }}"></div>
            <div class="col-md-3"><label class="form-label" for="data">Decorrenza</label><input type="date" class="form-control" id="data" name="data" required max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ old('data') }}"></div>
            <div class="col-md-3"><button type="submit" class="btn btn-danger w-100">Registra la decadenza</button></div>
        </form>
    @endif
</div>
@endif

@if ($gestisce && ! \App\Support\PerimetroSedi::limitato())
<div class="card mb-4"><div class="card-header">Regole</div>
    <form method="POST" action="{{ route('morosita.regole') }}" class="card-body row g-3">
        @csrf @method('PUT')
        <div class="col-12"><div class="form-check form-switch"><input type="hidden" name="attiva" value="0"><input type="checkbox" class="form-check-input" id="attiva" name="attiva" value="1" @checked(old('attiva', $regole->attiva))><label class="form-check-label" for="attiva">Usa la decadenza per morosità</label></div></div>
        <div class="col-md-4"><label class="form-label" for="articolo">Articolo dello statuto</label><input type="text" class="form-control" id="articolo" name="articolo" maxlength="100" value="{{ old('articolo', $regole->articolo) }}" placeholder="art. 7"></div>
        <div class="col-md-4"><label class="form-label" for="giorni_ritardo">Giorni dalla scadenza della quota</label><input type="number" class="form-control" id="giorni_ritardo" name="giorni_ritardo" min="1" max="1000" required value="{{ old('giorni_ritardo', $regole->giorni_ritardo) }}"></div>
        <div class="col-md-4"><label class="form-label" for="giorni_termine">Giorni concessi dal preavviso</label><input type="number" class="form-control" id="giorni_termine" name="giorni_termine" min="1" max="365" required value="{{ old('giorni_termine', $regole->giorni_termine) }}"></div>
        <div class="col-12"><label class="form-label" for="testo">Testo del preavviso</label><textarea class="form-control" id="testo" name="testo" rows="8" maxlength="5000">{{ old('testo', $regole->testo) }}</textarea><div class="form-text">Puoi usare @foreach (['NOME', 'COGNOME', 'ANNO_QUOTA', 'IMPORTO', 'TERMINE'] as $segnaposto)<code>{{ '{'.$segnaposto.'}' }}</code> @endforeach. Vuoto = testo predefinito.</div></div>
        <div class="col-12"><button type="submit" class="btn btn-outline-primary">Salva le regole</button></div>
    </form>
</div>
@endif
@endsection
