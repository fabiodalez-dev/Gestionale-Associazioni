@extends('layouts.app')

@section('title', 'Rimborsi sportivi')

@php $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €'; @endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-trophy me-2"></i>Rimborsi forfettari sportivi</h1>
    <a href="{{ route('rimborsi.index') }}" class="btn btn-outline-secondary">Tutti i rimborsi</a>
</div>
<p class="text-muted">Per i volontari sportivi, fino a {{ \App\Services\Economia\RimborsiSportivi::LIMITE_MESE }} € al mese a persona, per manifestazioni ed eventi riconosciuti (art. 29 D.Lgs. 36/2021). Non spettano a chi ha un rapporto retribuito con l'associazione. Quali attività valgono lo decide una delibera: verificale con il consulente e con l'ente di affiliazione.</p>

@if ($daApprovare > 0)<div class="alert alert-info">{{ $daApprovare === 1 ? 'Un rimborso forfettario aspetta' : $daApprovare.' rimborsi forfettari aspettano' }} l'approvazione: <a href="{{ route('rimborsi.index', ['stato' => 'richiesto']) }}">vedi</a>.</div>@endif

@can('create', \App\Models\RimborsoSpese::class)
<div class="row g-3 mb-4">
    <div class="col-lg-7"><div class="card h-100"><div class="card-header">Nuovo rimborso</div><div class="card-body">
        @if ($impostazioni->delibera === '')
            <p class="mb-0">Scrivi prima gli estremi della delibera che ammette i rimborsi forfettari.</p>
        @else
            <form method="POST" action="{{ route('rimborsi-sportivi.store') }}" class="row g-2">
                @csrf
                <div class="col-md-6"><label class="form-label" for="socio_id">Volontario</label><select class="form-select" id="socio_id" name="socio_id" required><option value="">Scegli</option>@foreach ($soci as $socio)<option value="{{ $socio->id }}" @selected(old('socio_id') === $socio->id)>{{ $socio->cognome }} {{ $socio->nome }} (n. {{ $socio->numero_socio }})</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label" for="manifestazione">Manifestazione o evento</label><input type="text" class="form-control" id="manifestazione" name="manifestazione" maxlength="180" required value="{{ old('manifestazione') }}"></div>
                <div class="col-md-4"><label class="form-label" for="data">Data</label><input type="date" class="form-control" id="data" name="data" required max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ old('data') }}"></div>
                <div class="col-md-4"><label class="form-label" for="importo">Importo</label><input type="number" step="0.01" min="0.01" max="{{ \App\Services\Economia\RimborsiSportivi::LIMITE_MESE }}" class="form-control" id="importo" name="importo" required value="{{ old('importo') }}"></div>
                <div class="col-md-4 d-flex align-items-end"><button type="submit" class="btn btn-primary w-100">Registra</button></div>
            </form>
        @endif
    </div></div></div>
    <div class="col-lg-5"><div class="card h-100"><div class="card-header">Delibera</div><div class="card-body">
        <form method="POST" action="{{ route('rimborsi-sportivi.impostazione') }}">
            @csrf @method('PUT')
            <label class="form-label" for="delibera">Estremi della delibera</label><input type="text" class="form-control mb-2" id="delibera" name="delibera" maxlength="200" value="{{ old('delibera', $impostazioni->delibera) }}" placeholder="Consiglio direttivo del 10/01/2027, n. 2">
            <label class="form-label" for="attivita">Attività ammesse</label><textarea class="form-control mb-2" id="attivita" name="attivita" rows="2" maxlength="2000">{{ old('attivita', $impostazioni->attivita) }}</textarea>
            <button type="submit" class="btn btn-outline-primary">Salva</button>
        </form>
    </div></div></div>
</div>
@endcan

<form method="GET" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="anno">Anno</label><input type="number" class="form-control form-control-sm" id="anno" name="anno" min="2023" max="{{ \App\Support\OraItaliana::oggi()->year + 1 }}" value="{{ $anno }}"></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="trimestre">Trimestre</label><select class="form-select form-select-sm" id="trimestre" name="trimestre">@foreach ([1 => 'gennaio-marzo', 2 => 'aprile-giugno', 3 => 'luglio-settembre', 4 => 'ottobre-dicembre'] as $n => $nome)<option value="{{ $n }}" @selected($trimestre === $n)>{{ $nome }}</option>@endforeach</select></div>
    <div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-primary">Mostra</button></div>
    @if ($tutte && $righe->isNotEmpty() && auth()->user()->vedeRecapiti())<div class="col-auto"><a class="btn btn-sm btn-outline-secondary" href="{{ route('rimborsi-sportivi.export', ['anno' => $anno, 'trimestre' => $trimestre]) }}">Scarica CSV</a></div>@endif
</form>

<div class="card mb-4">
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Volontario</th><th>Manifestazione</th><th>Data</th><th class="text-end">Importo</th><th>Pagato</th></tr></thead>
        <tbody>
            @forelse ($righe as $r)
                <tr><td>{{ $r->socio?->nome_completo ?? 'Socio di un\'altra sede' }}</td><td><a href="{{ route('rimborsi.show', $r) }}">{{ $r->manifestazione }}</a></td><td>{{ $r->data_manifestazione?->format('d/m/Y') }}</td><td class="text-end">{{ $euro($r->totale) }}</td><td>{{ $r->pagato_il?->format('d/m/Y') ?? 'da pagare' }}</td></tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Nessun rimborso approvato per questo trimestre.</td></tr>
            @endforelse
            @if ($righe->isNotEmpty())<tr class="fw-bold"><td colspan="3">Totale</td><td class="text-end">{{ $euro($righe->sum('totale')) }}</td><td></td></tr>@endif
        </tbody>
    </table></div>
    @if ($righe->isNotEmpty())
        <div class="card-footer d-flex justify-content-between flex-wrap align-items-center gap-2">
            <span>{{ $cambiato ? 'L\'elenco è cambiato dopo la comunicazione al Registro: aggiornala entro il '.$entro->format('d/m/Y').'.' : ($comunicato ? 'Comunicato al Registro delle attività sportive.' : 'Nomi e importi vanno comunicati al Registro delle attività sportive entro il '.$entro->format('d/m/Y').'.') }}</span>
            @if ($tutte)@can('create', \App\Models\RimborsoSpese::class)
                <form method="POST" action="{{ route('rimborsi-sportivi.comunicato') }}">@csrf<input type="hidden" name="anno" value="{{ $anno }}"><input type="hidden" name="trimestre" value="{{ $trimestre }}"><input type="hidden" name="fatto" value="{{ $comunicato ? 0 : 1 }}"><button type="submit" class="btn btn-sm {{ $comunicato ? 'btn-outline-secondary' : 'btn-primary' }}">{{ $comunicato ? 'Segna da comunicare' : 'Segna comunicato' }}</button></form>
            @endcan @endif
        </div>
    @endif
</div>
@endsection
