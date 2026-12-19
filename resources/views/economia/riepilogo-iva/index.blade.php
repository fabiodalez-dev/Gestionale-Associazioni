@extends('layouts.app')

@section('title', 'Attività commerciali e IVA')

@php
    /** @var \App\Services\Economia\RiepilogoIva $riepilogo */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $periodo = ['dal' => $riepilogo->dal->toDateString(), 'al' => $riepilogo->al->toDateString()];
    $vendite = $perAliquota->where('tipo', \App\Models\Movimento::TIPO_ENTRATA);
    $acquisti = $perAliquota->where('tipo', \App\Models\Movimento::TIPO_USCITA);
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-percent me-2"></i>Attività istituzionali e commerciali</h1>
        <p class="text-muted mb-0">Entrate e uscite divise per natura; per le commerciali, imponibile e IVA per aliquota.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('categorie-movimento.index') }}" class="btn btn-outline-secondary"><i class="bi bi-tags me-1"></i>Categorie</a>
        <a href="{{ route('riepilogo-iva.csv', $periodo) }}" class="btn btn-outline-primary"><i class="bi bi-filetype-csv me-1"></i>Esporta CSV</a>
    </div>
</div>

<form method="GET" action="{{ route('riepilogo-iva.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-3">
        <label class="form-label small mb-1" for="dal">Dal</label>
        <input type="date" class="form-control form-control-sm" id="dal" name="dal" value="{{ $periodo['dal'] }}">
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label small mb-1" for="al">Al</label>
        <input type="date" class="form-control form-control-sm" id="al" name="al" value="{{ $periodo['al'] }}">
    </div>
    <div class="col-12 col-md-2">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Aggiorna</button>
    </div>
</form>

<div class="alert alert-light border small">
    <i class="bi bi-info-circle me-1"></i>Un riepilogo di controllo costruito sulle categorie della prima nota: non sostituisce la liquidazione periodica dell'IVA né le scelte del commercialista (per esempio il regime forfettario della legge 398/1991). I movimenti senza categoria contano come istituzionali.
</div>

<div class="table-responsive mb-4">
    <table class="table align-middle">
        <thead>
            <tr>
                <th></th>
                <th class="text-end">Istituzionale</th>
                <th class="text-end">Commerciale</th>
                <th class="text-end">Totale</th>
            </tr>
        </thead>
        <tbody>
            @foreach (['entrate' => 'Entrate', 'uscite' => 'Uscite'] as $chiave => $etichetta)
                <tr>
                    <th scope="row">{{ $etichetta }}</th>
                    <td class="text-end text-nowrap">{{ $euro($totali[$chiave]['istituzionale']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($totali[$chiave]['commerciale']) }}</td>
                    <td class="text-end text-nowrap fw-semibold">{{ $euro($totali[$chiave]['totale']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">IVA a debito (vendite)</div>
            <div class="fs-5 fw-semibold">{{ $euro($saldoIva['iva_vendite']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">IVA detraibile (acquisti)</div>
            <div class="fs-5 fw-semibold">{{ $euro($saldoIva['iva_detraibile']) }}</div>
            @if ($saldoIva['iva_indetraibile'] > 0)
                <div class="small text-muted">Indetraibile: {{ $euro($saldoIva['iva_indetraibile']) }}</div>
            @endif
        </div></div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Saldo IVA del periodo</div>
            <div class="fs-5 fw-semibold {{ $saldoIva['saldo'] > 0 ? 'text-danger' : 'text-success' }}">{{ $euro($saldoIva['saldo']) }}</div>
            <div class="small text-muted">{{ $saldoIva['saldo'] > 0 ? 'A debito' : ($saldoIva['saldo'] < 0 ? 'A credito' : 'In pareggio') }}: IVA delle vendite meno IVA detraibile degli acquisti.</div>
        </div></div>
    </div>
</div>

@foreach (['Vendite (entrate commerciali)' => $vendite, 'Acquisti (uscite commerciali)' => $acquisti] as $titolo => $gruppi)
    <h2 class="h5 mt-2">{{ $titolo }}</h2>
    @if ($gruppi->isEmpty())
        <p class="text-muted small mb-4">Nessun movimento commerciale nel periodo.</p>
    @else
        @php $sonoAcquisti = $gruppi->first()['tipo'] === \App\Models\Movimento::TIPO_USCITA; @endphp
        <div class="table-responsive mb-4">
            <table class="table table-sm table-hover align-middle">
                <thead>
                    <tr>
                        <th>Trattamento IVA</th>
                        <th class="text-end">Movimenti</th>
                        <th class="text-end">Lordo</th>
                        <th class="text-end">Imponibile</th>
                        <th class="text-end">IVA</th>
                        @if ($sonoAcquisti)
                            <th class="text-end">IVA detraibile</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($gruppi as $gruppo)
                        <tr>
                            <td title="{{ $gruppo['natura_iva'] ? (\App\Models\CategoriaMovimento::NATURE_IVA[$gruppo['natura_iva']] ?? '') : '' }}">{{ $gruppo['trattamento'] }}</td>
                            <td class="text-end">{{ $gruppo['numero'] }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['lordo']) }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['imponibile']) }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['iva']) }}</td>
                            @if ($sonoAcquisti)
                                <td class="text-end text-nowrap">{{ $euro($gruppo['iva_detraibile']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Totale</td>
                        <td class="text-end">{{ $gruppi->sum('numero') }}</td>
                        <td class="text-end text-nowrap">{{ $euro($gruppi->sum('lordo')) }}</td>
                        <td class="text-end text-nowrap">{{ $euro($gruppi->sum('imponibile')) }}</td>
                        <td class="text-end text-nowrap">{{ $euro($gruppi->sum('iva')) }}</td>
                        @if ($sonoAcquisti)
                            <td class="text-end text-nowrap">{{ $euro($gruppi->sum('iva_detraibile')) }}</td>
                        @endif
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
@endforeach
@endsection
