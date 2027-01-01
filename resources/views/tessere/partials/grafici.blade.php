{{-- Grafici delle tessere filtrate: la ricerca senza ricaricare li riscrive insieme all'elenco. $aggregati, $annoScritto --}}
@if ($aggregati->isNotEmpty())
<div class="row mb-3" data-aggregati="{{ $aggregati->toJson() }}">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">Tesserati per Tipo</div>
            <div class="card-body">
                <canvas id="chartTesserati" height="200" role="img" aria-label="Tesserati per tipo, {{ $annoScritto }}: {{ $aggregati->sum('cnt') }} in tutto. I valori di ogni tipo sono nella tabella qui sotto."></canvas>
                @include('partials.dati-grafico', ['titolo' => 'Tesserati per tipo', 'colonne' => ['Tipo', 'Tesserati'], 'righe' => $aggregati->map(fn (array $r): array => [$r['tipo'], $r['cnt']])])
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">Ricavi per Tipo (teorici)</div>
            <div class="card-body">
                <canvas id="chartRicavi" height="200" role="img" aria-label="Ricavi teorici per tipo, {{ $annoScritto }}: {{ number_format($aggregati->sum('ricavi'), 2, ',', '.') }} € in tutto. I valori di ogni tipo sono nella tabella qui sotto."></canvas>
                @include('partials.dati-grafico', ['titolo' => 'Ricavi teorici per tipo', 'colonne' => ['Tipo', 'Ricavi'], 'righe' => $aggregati->map(fn (array $r): array => [$r['tipo'], number_format($r['ricavi'], 2, ',', '.').' €'])])
            </div>
        </div>
    </div>
</div>
@endif
