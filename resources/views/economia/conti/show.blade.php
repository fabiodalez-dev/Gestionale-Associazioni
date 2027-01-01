@extends('layouts.app')

@section('title', $conto->nome)

@php $euro = fn (float $v) => number_format($v, 2, ',', '.').' €'; @endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0"><i class="bi bi-safe me-2"></i>{{ $conto->nome }}</h1><span class="text-muted">{{ \App\Models\Conto::TIPI[$conto->tipo] ?? $conto->tipo }}@if ($conto->iban), {{ $conto->iban }}@endif</span></div>
    <div class="text-end"><div class="small text-muted">Saldo di oggi</div><div class="fs-3" data-saldo>{{ $euro($saldo ?? 0) }}</div></div>
</div>
<p><a href="{{ route('conti.index') }}">Tutti i conti</a></p>

@can('muovi', $conto)
<div class="row g-3 mb-4">
    @if ($altri->isNotEmpty())
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Sposta denaro</div>
        <form method="POST" action="{{ route('conti.giroconti.store', $conto) }}" class="card-body row g-2">
            @csrf
            <div class="col-md-6"><label class="form-label" for="a_conto_id">Verso</label><select class="form-select" id="a_conto_id" name="a_conto_id" required>@foreach ($altri as $altro)<option value="{{ $altro->id }}" @selected(old('a_conto_id') === $altro->id)>{{ $altro->nome }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label" for="importo">Importo</label><input type="number" step="0.01" min="0.01" class="form-control" id="importo" name="importo" required value="{{ old('importo') }}"></div>
            <div class="col-md-3"><label class="form-label" for="data">Data</label><input type="date" class="form-control" id="data" name="data" required max="{{ now('Europe/Rome')->toDateString() }}" value="{{ old('data', now('Europe/Rome')->toDateString()) }}"></div>
            <div class="col-md-9"><label class="form-label" for="descrizione">Nota</label><input type="text" class="form-control" id="descrizione" name="descrizione" maxlength="200" value="{{ old('descrizione') }}"></div>
            <div class="col-md-3 d-flex align-items-end"><button type="submit" class="btn btn-primary w-100">Registra</button></div>
        </form>
    </div></div>
    @endif
    @if ($conto->tipo === \App\Models\Conto::CASSA)
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Conta di cassa</div>
        <div class="card-body">
            <form method="POST" action="{{ route('conti.conte.store', $conto) }}" class="row g-2">
                @csrf
                <div class="col-md-4"><label class="form-label" for="contato">Contato oggi</label><input type="number" step="0.01" min="0" class="form-control" id="contato" name="contato" required></div>
                <div class="col-md-5"><label class="form-label" for="nota">Nota</label><input type="text" class="form-control" id="nota" name="nota" maxlength="500"></div>
                <div class="col-md-3 d-flex align-items-end"><button type="submit" class="btn btn-primary w-100">Registra</button></div>
            </form>
            @if ($conte->isNotEmpty())
                <ul class="list-unstyled small mt-3 mb-0">@foreach ($conte as $conta)<li>{{ $conta->data->format('d/m/Y') }}: contati {{ $euro((float) $conta->contato) }}, attesi {{ $euro((float) $conta->atteso) }}, <strong class="{{ $conta->differenza() === 0.0 ? 'text-success' : 'text-danger' }}">{{ $conta->differenza() === 0.0 ? 'torna' : 'differenza '.$euro($conta->differenza()) }}</strong>@if ($conta->nota) ({{ $conta->nota }})@endif{{ $conta->registrataDa ? ', '.$conta->registrataDa->nome_completo : '' }}</li>@endforeach</ul>
            @endif
        </div>
    </div></div>
    @endif
</div>
@endcan

<form method="GET" action="{{ route('conti.show', $conto) }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="anno">Anno</label><input type="number" class="form-control form-control-sm" id="anno" name="anno" min="2000" max="{{ \App\Support\OraItaliana::oggi()->year + 1 }}" value="{{ $anno }}"></div>
    <div class="col-6 col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary">Aggiorna</button></div>
</form>
<div class="card mb-4"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Data</th><th>Descrizione</th><th class="text-end">Importo</th><th class="text-end">Saldo</th><th></th></tr></thead>
    <tbody>
        <tr><td></td><td class="text-muted">Saldo di partenza</td><td></td><td class="text-end">{{ $euro($estratto['iniziale']) }}</td><td></td></tr>
        @foreach ($estratto['righe'] as $riga)
            <tr>
                <td>{{ $riga['data']->format('d/m/Y') }}</td><td>{{ $riga['descrizione'] }}</td>
                <td class="text-end {{ $riga['importo'] < 0 ? 'text-danger' : 'text-success' }}">{{ $euro($riga['importo']) }}</td><td class="text-end">{{ $euro($riga['saldo']) }}</td>
                <td class="text-end">@if ($riga['giroconto'] && auth()->user()?->can('annulla', $conto))<form method="POST" action="{{ route('conti.giroconti.destroy', $riga['giroconto']) }}" data-conferma="Eliminare questo giroconto?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina giroconto"><i class="bi bi-trash"></i></button></form>@endif</td>
            </tr>
        @endforeach
    </tbody>
</table></div></div>

@can('update', $conto)
<div class="card mb-4"><div class="card-header">Dati del conto</div><div class="card-body">
    <form method="POST" action="{{ route('conti.update', $conto) }}">@csrf @method('PUT') @include('economia.conti._campi')<button type="submit" class="btn btn-primary mt-3">Salva</button></form>
    <form method="POST" action="{{ route('conti.destroy', $conto) }}" class="mt-3" data-conferma="Eliminare questo conto?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>
</div></div>
@endcan
@endsection
