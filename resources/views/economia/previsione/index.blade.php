@extends('layouts.app')

@section('title', 'Previsione di cassa')

@php
    $euro = fn (int $centesimi) => ($centesimi < 0 ? '−' : '').'€ '.number_format(abs($centesimi) / 100, 2, ',', '.');
    $limite = (int) round($soglia * 100);
    $sotto = array_filter($previsione['mesi'], fn ($m) => $m['minimo'] < $limite);
    $percentuali = $previsione['percentuali'];
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar-range me-2"></i>Previsione di cassa</h1>
    <div class="d-flex gap-2 flex-wrap">
        <form method="GET"><label class="visually-hidden" for="mesi">Periodo</label><select class="form-select" id="mesi" name="mesi" data-invio-automatico>@foreach (\App\Services\Economia\PrevisioneCassa::PERIODI as $n)<option value="{{ $n }}" @selected($n === $mesi)>Prossimi {{ $n }} mesi</option>@endforeach</select></form>
        @if ($previsione['conti'] !== [])<a href="{{ route('previsione-cassa.export', ['mesi' => $mesi]) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-excel me-1"></i>Esporta Excel</a>@endif
    </div>
</div>

@if ($previsione['conti'] === [])
    <div class="alert alert-info">
        <p class="mb-2">Per la previsione serve almeno un conto attivo con il saldo iniziale: senza, non si sa da quale cifra partire.</p>
        <a href="{{ route('conti.index') }}" class="btn btn-primary">Vai a Conti e casse</a>
    </div>
@else
    @if ($sotto !== [])
        <div class="alert alert-warning" role="status">
            <i class="bi bi-exclamation-triangle me-1"></i>Il saldo previsto scende sotto {{ $euro($limite) }} a {{ collect($sotto)->map(fn ($m) => $m['inizio']->translatedFormat('F Y'))->join(', ', ' e ') }}.
        </div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-md-6"><div class="card h-100"><div class="card-body">
            <div class="text-muted">Nei conti oggi</div>
            <div class="fs-4 fw-semibold">{{ $euro($previsione['saldo']) }}</div>
            <ul class="list-unstyled mb-0">@foreach ($previsione['conti'] as $conto)<li>{{ $conto['nome'] }}: {{ $euro((int) round($conto['saldo'] * 100)) }}</li>@endforeach</ul>
            @if ($previsione['senza_conto'] > 0)<p class="mb-0 mt-2">{{ $previsione['senza_conto'] === 1 ? 'Un movimento è senza conto' : $previsione['senza_conto'].' movimenti sono senza conto' }}: il saldo non ne tiene conto. <a href="{{ route('conti.index') }}">Assegna il conto</a>.</p>@endif
        </div></div></div>
        <div class="col-md-6"><div class="card h-100"><div class="card-body">
            @can('create', \App\Models\Conto::class)
                <form method="POST" action="{{ route('previsione-cassa.soglia') }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="mesi" value="{{ $mesi }}">
                    <label for="soglia" class="form-label">Avvisa quando il saldo scende sotto (€)</label>
                    <div class="d-flex gap-2">
                        <input type="number" step="0.01" min="0" class="form-control @error('soglia') is-invalid @enderror" id="soglia" name="soglia" value="{{ old('soglia', number_format($soglia, 2, '.', '')) }}" required>
                        <button type="submit" class="btn btn-outline-primary">Salva</button>
                    </div>
                    @error('soglia')<div class="text-danger mt-1">{{ $message }}</div>@enderror
                </form>
            @else
                <div class="text-muted">Soglia di avviso</div>
                <div class="fs-4 fw-semibold">{{ $euro($limite) }}</div>
            @endcan
        </div></div></div>
    </div>

    <div class="table-responsive mb-4"><table class="table align-middle">
        <thead><tr><th>Mese</th><th class="text-end">Entrate attese</th><th class="text-end">Uscite attese</th><th class="text-end">Punto più basso</th><th class="text-end">Saldo a fine mese</th></tr></thead>
        <tbody>
            @foreach ($previsione['mesi'] as $mese)
                <tr @class(['table-warning' => $mese['minimo'] < $limite])>
                    <td>{{ ucfirst($mese['inizio']->translatedFormat('F Y')) }}@if ($loop->first) <span class="text-muted">(da oggi)</span>@endif</td>
                    <td class="text-end text-nowrap">{{ $euro($mese['entrate']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($mese['uscite']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($mese['minimo']) }}@if ($mese['minimo'] < $limite)<span class="visually-hidden"> sotto la soglia</span>@endif</td>
                    <td class="text-end text-nowrap fw-semibold">{{ $euro($mese['saldo']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table></div>

    <h2 class="h5">Dettaglio</h2>
    @if ($riservate !== [])<p class="text-muted">Per le voci che non puoi aprire vedi solo il totale.</p>@endif
    @foreach ($previsione['mesi'] as $mese)
        @continue($mese['voci'] === [])
        <details class="card mb-2">
            <summary class="card-header py-2">{{ ucfirst($mese['inizio']->translatedFormat('F Y')) }}</summary>
            @include('economia.previsione._voci', ['voci' => $mese['voci'], 'campo' => 'centesimi'])
        </details>
    @endforeach
@endif

@foreach (['scadute' => ['Scadute e non ancora saldate', 'La data è passata: non si sa quando arriveranno o quando saranno pagate, quindi non sono nella tabella.'], 'senza_data' => ['Senza una data', 'Non si sa in quale mese metterle, quindi non sono nella tabella.']] as $gruppo => [$titolo, $spiegazione])
    @continue($previsione[$gruppo] === [])
    @php
        $entrate = array_sum(array_map(fn ($v) => max(0, $v['pieno']), $previsione[$gruppo]));
        $uscite = array_sum(array_map(fn ($v) => max(0, -$v['pieno']), $previsione[$gruppo]));
    @endphp
    <h2 class="h5 mt-4">{{ $titolo }}</h2>
    <p>{{ $spiegazione }} Da incassare {{ $euro($entrate) }}, da pagare {{ $euro($uscite) }}.</p>
    <details class="card mb-2">
        <summary class="card-header py-2">Vedi le voci</summary>
        @include('economia.previsione._voci', ['voci' => $previsione[$gruppo], 'campo' => 'pieno'])
    </details>
@endforeach

<h2 class="h5 mt-4">Che cosa comprende</h2>
<ul>
    <li>Quote e rate dei corsi non pagate, alla loro scadenza.
        @if ($percentuali['associative'] !== null)Le quote associative contano per il {{ $percentuali['associative'] }}%, la parte pagata nell'esercizio scorso.@else Le quote associative contano per intero: nell'esercizio scorso non ce n'erano.@endif
        @if ($percentuali['altre'] !== null)Corsi, carnet e spazi per il {{ $percentuali['altre'] }}%.@endif
        Chi ha già pagato le quote dello stesso mese è compreso in quella parte.</li>
    <li>Saldi degli eventi per cui è stato pagato l'acconto.</li>
    <li>Fatture emesse da incassare e fatture dei fornitori da pagare, alla scadenza.</li>
    <li>Contributi dei bandi vinti, alla data del rendiconto: l'importo assegnato meno le entrate del progetto collegato.</li>
    <li>Donazioni ricorrenti attive e movimenti ricorrenti, date da registrare comprese.</li>
    <li>Movimenti già scritti in prima nota con una data futura.</li>
    <li>Rimborsi approvati, rimborsi degli eventi da fare e compensi liquidati: non hanno una scadenza, quindi contano da oggi.</li>
</ul>
<h2 class="h5">Che cosa non comprende</h2>
<ul class="mb-4">
    <li>Quote non ancora create, donazioni singole, cinque per mille, prenotazioni senza acconto pagato, sponsor.</li>
    <li>Imposte e ritenute da versare: per averle in previsione aggiungi un movimento ricorrente.</li>
    <li>Commissioni sui pagamenti online e giorni di accredito.</li>
    <li>I giroconti, che spostano denaro fra i conti dell'associazione senza cambiarne il totale.</li>
</ul>
<p class="text-muted">Se una spesa è sia un movimento ricorrente sia una fattura del fornitore, conta due volte finché non registri o salti la data del movimento ricorrente.</p>
@endsection
