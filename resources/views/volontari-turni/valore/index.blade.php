@extends('layouts.app')

@section('title', 'Valore delle ore - '.session('app_name', config('app.name')))

@php
    $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €';
    $ore = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $totali = $riepilogo['totali'];
    $tariffe = $predefinita !== null || $mansioni->whereNotNull('valore_orario')->isNotEmpty();
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-cash-coin me-2"></i>Valore delle ore</h1>
        <p class="text-muted mb-0">Quanto vale il lavoro dei volontari, per il rendiconto, il bilancio sociale e i bandi.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('registro-ore.index') }}" class="btn btn-outline-secondary">Registro ore</a>
        <a href="{{ route('valore-ore.export', ['dal' => $dal, 'al' => $al]) }}" class="btn btn-outline-secondary">Scarica CSV</a>
    </div>
</div>

<form method="GET" action="{{ route('valore-ore.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal</label><input type="date" class="form-control" id="dal" name="dal" value="{{ $dal }}" required></div>
    <div class="col-6 col-md-3"><label class="form-label" for="al">Al</label><input type="date" class="form-control" id="al" name="al" value="{{ $al }}" required></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra</button></div>
</form>

<p data-totali><strong>{{ $ore($totali['ore']) }} ore</strong> di volontari iscritti nel registro, per un valore di <strong>{{ $euro($totali['valore']) }}</strong>.</p>
@if ($totali['senza_tariffa'] > 0)
    <div class="alert alert-warning" data-senza-tariffa>
        <p class="mb-0">{{ $ore($totali['senza_tariffa']) }} ore non hanno una tariffa e nel valore non ci sono. {{ $tariffe ? 'Le tariffe valgono per le ore registrate dopo averle scritte.' : (auth()->user()?->can('manageSettings', $associazione) ? 'Scrivi le tariffe qui sotto.' : 'Le tariffe le scrive l\'amministratore.') }}</p>
        @if ($tariffe)
            @can('manageSettings', $associazione)
                <form method="POST" action="{{ route('valore-ore.completa') }}" class="mt-2" data-conferma="Assegnare le tariffe di oggi alle ore del periodo che non ne hanno una? Le altre non cambiano.">
                    @csrf
                    <input type="hidden" name="dal" value="{{ $dal }}">
                    <input type="hidden" name="al" value="{{ $al }}">
                    <button type="submit" class="btn btn-outline-primary">Usa le tariffe di oggi per queste ore</button>
                </form>
            @endcan
        @endif
    </div>
@endif
@if ($totali['fuori_registro'] > 0)
    <p class="text-muted" data-fuori-registro>Altre {{ $ore($totali['fuori_registro']) }} ore non contano: quel giorno chi le ha prestate non era iscritto nel registro dei volontari.</p>
@endif

@if ($totali['ore'] > 0)
    <div class="row g-3 mb-4">
        @foreach ($riepilogo['gruppi'] as $titolo => $righe)
            <div class="col-lg-4">
                <table class="table align-middle">
                    <thead><tr><th>{{ $titolo }}</th><th class="text-end">Ore</th><th class="text-end">Valore</th></tr></thead>
                    <tbody>
                        @foreach ($righe as $riga)
                            <tr><td class="text-break">{{ $riga['nome'] }}</td><td class="text-end">{{ $ore($riga['ore']) }}</td><td class="text-end text-nowrap">{{ $euro($riga['valore']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    </div>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Tariffe orarie</h2></div>
    <div class="card-body">
        <p>La legge chiede la retribuzione oraria lorda dei contratti collettivi per la stessa qualifica (<a href="{{ \App\Support\SoglieDiLegge::norma('diverse')['url'] }}" target="_blank" rel="noopener">art. 3, comma 3, DM 107/2021</a>). Quale contratto usare lo decidi con il consulente. Una tariffa nuova vale per le ore registrate da quel momento: quelle già registrate tengono la loro.</p>
        @can('manageSettings', $associazione)
            <form method="POST" action="{{ route('valore-ore.tariffe') }}">
                @csrf @method('PUT')
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-4">
                        <label class="form-label" for="predefinita">Mansioni senza una tariffa loro (€ all'ora)</label>
                        <input type="number" class="form-control @error('predefinita') is-invalid @enderror" id="predefinita" name="predefinita" step="0.01" min="0.01" max="999.99" value="{{ old('predefinita', $predefinita) }}">
                        @error('predefinita')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @foreach ($mansioni as $mansione)
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label text-break" for="mansione-{{ $mansione->id }}">{{ $mansione->nome }}</label>
                            <input type="number" class="form-control @error('mansioni.'.$mansione->id) is-invalid @enderror" id="mansione-{{ $mansione->id }}" name="mansioni[{{ $mansione->id }}]" step="0.01" min="0.01" max="999.99" value="{{ old('mansioni.'.$mansione->id, $mansione->valore_orario) }}">
                            @error('mansioni.'.$mansione->id)<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                </div>
                <button type="submit" class="btn btn-primary mt-3">Salva le tariffe</button>
            </form>
        @else
            <p class="mb-0">{{ $predefinita === null ? 'Nessuna tariffa per le mansioni senza una loro.' : 'Mansioni senza una tariffa loro: '.$euro($predefinita).' all\'ora.' }}
                @foreach ($mansioni->whereNotNull('valore_orario') as $mansione){{ $mansione->nome }}: {{ $euro($mansione->valore_orario) }}.@endforeach</p>
        @endcan
    </div>
</div>
@endsection
