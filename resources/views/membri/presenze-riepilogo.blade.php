@extends('layouts.app')

@section('title', 'Presenze in sede - '.session('app_name', config('app.name')))

@section('content')
@php
    $maxGiorno = max(1, max($riepilogo['per_giorno'] ?: [0]));
    $maxFascia = max(1, max($riepilogo['per_fascia']));
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2"><i class="bi bi-door-open me-2"></i>Presenze in sede</h1>
        <p class="text-muted mb-0">Ingressi registrati dal kiosk dal {{ $da->format('d/m/Y') }} al {{ $a->format('d/m/Y') }}{{ $sede ? ' · '.$sede->nome : '' }}</p>
    </div>
    @can('create', \App\Models\PresenzaSede::class)
    <a href="{{ route('presenze-sede.kiosk') }}" class="btn btn-primary"><i class="bi bi-display me-1"></i>Apri il kiosk</a>
    @endcan
</div>

<form method="GET" action="{{ route('presenze-sede.index') }}" class="row g-2 mb-4 align-items-end">
    @if ($sedi->count() > 1)
    <div class="col-sm-4 col-md-3">
        <label for="filtroSede" class="form-label small mb-1">Sede</label>
        <select name="sede_id" id="filtroSede" class="form-select form-select-sm">
            <option value="">Tutte le sedi</option>
            @foreach ($sedi as $s)
                <option value="{{ $s->id }}" @selected($sede && $sede->id === $s->id)>{{ $s->nome }}</option>
            @endforeach
        </select>
    </div>
    @endif
    <div class="col-6 col-sm-3 col-md-2">
        <label for="filtroDa" class="form-label small mb-1">Dal</label>
        <input type="date" name="da" id="filtroDa" class="form-control form-control-sm" value="{{ $da->toDateString() }}">
    </div>
    <div class="col-6 col-sm-3 col-md-2">
        <label for="filtroA" class="form-label small mb-1">Al</label>
        <input type="date" name="a" id="filtroA" class="form-control form-control-sm" value="{{ $a->toDateString() }}">
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-funnel me-1"></i>Filtra</button>
    </div>
</form>

<div class="row g-3 mb-4">
    @foreach ([['Oggi', $riepilogo['oggi']], ['Nel periodo', $riepilogo['totale']], ['Soci', $riepilogo['soci']], ['Ospiti', $riepilogo['ospiti']]] as [$etichetta, $valore])
    <div class="col-6 col-md-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">{{ $etichetta }}</div>
            <div class="fs-3 fw-bold" data-stat="{{ \Illuminate\Support\Str::slug($etichetta) }}">{{ $valore }}</div>
        </div></div>
    </div>
    @endforeach
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card h-100"><div class="card-body">
            <div class="section-label mb-2">Per giorno</div>
            <div class="table-responsive" style="max-height: 360px;">
                <table class="table table-sm align-middle mb-0">
                    <tbody>
                    @foreach (array_reverse($riepilogo['per_giorno'], true) as $giorno => $n)
                        <tr>
                            <td class="text-nowrap small" style="width: 110px;">{{ \Illuminate\Support\Carbon::parse($giorno)->format('d/m/Y') }}</td>
                            <td><div class="bg-primary rounded" style="height: 10px; width: {{ round($n / $maxGiorno * 100) }}%;"></div></td>
                            <td class="text-end small" style="width: 48px;">{{ $n }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100"><div class="card-body">
            <div class="section-label mb-2">Per fascia oraria</div>
            <table class="table table-sm align-middle mb-0">
                <tbody>
                @foreach ($riepilogo['per_fascia'] as $ora => $n)
                    @if ($n > 0)
                    <tr>
                        <td class="text-nowrap small" style="width: 110px;">{{ sprintf('%02d:00–%02d:59', $ora, $ora) }}</td>
                        <td><div class="bg-success rounded" style="height: 10px; width: {{ round($n / $maxFascia * 100) }}%;"></div></td>
                        <td class="text-end small" style="width: 48px;">{{ $n }}</td>
                    </tr>
                    @endif
                @endforeach
                </tbody>
            </table>
            @if ($riepilogo['totale'] === 0)
                <p class="text-muted small mb-0">Nessun ingresso nel periodo.</p>
            @endif
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card"><div class="card-body">
            <div class="section-label mb-2">Soci più presenti</div>
            @forelse ($riepilogo['top_soci'] as $riga)
                <div class="d-flex justify-content-between border-bottom py-1">
                    <span>{{ $riga['nome'] }}</span><span class="fw-semibold">{{ $riga['presenze'] }}</span>
                </div>
            @empty
                <p class="text-muted small mb-0">Nessun socio nel periodo.</p>
            @endforelse
        </div></div>
    </div>
    <div class="col-lg-7">
        <div class="card"><div class="card-body">
            <div class="section-label mb-2">Ultimi ingressi</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Quando</th><th>Chi</th><th>Modo</th>@if ($sedi->count() > 1)<th>Sede</th>@endif<th></th></tr></thead>
                    <tbody>
                    @forelse ($ultimi as $p)
                        <tr>
                            <td class="text-nowrap small">{{ \App\Support\OraItaliana::di($p->entrata_at)?->format('d/m H:i') }}</td>
                            <td>
                                @if ($p->anonimizzata_at)
                                    <span class="text-muted">{{ $p->isOspite() ? 'Ospite' : 'Socio' }} (anonimizzato)</span>
                                @elseif ($p->isOspite())
                                    {{ $p->nome_ospite }} <span class="badge bg-secondary">ospite</span>
                                    @if ($p->motivo)<div class="small text-muted">{{ $p->motivo }}</div>@endif
                                @else
                                    {{ $p->socio?->nome_completo ?? 'Socio' }}
                                @endif
                            </td>
                            <td class="small">{{ ['tessera' => 'Tessera', 'nome' => 'Per nome', 'ospite' => 'Ospite'][$p->metodo] ?? $p->metodo }}</td>
                            @if ($sedi->count() > 1)<td class="small">{{ $p->sede?->nome ?? '—' }}</td>@endif
                            <td class="text-end">
                                @can('delete', $p)
                                <form method="POST" action="{{ route('presenze-sede.destroy', $p) }}" data-conferma="Eliminare questo ingresso?">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina"><i class="bi bi-trash"></i></button>
                                </form>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted small">Nessun ingresso registrato.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
</div>
@endsection
