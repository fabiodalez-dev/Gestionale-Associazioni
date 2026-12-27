@extends('layouts.app')

@section('title', 'Riepilogo IVA')

{{-- Riepilogo IVA della prima nota (modalità ASD/SSD, issue #83) --}}
@php
    /** @var \App\Services\Economia\RiepilogoIva $riepilogo */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $periodo = ['dal' => $riepilogo->dal->toDateString(), 'al' => $riepilogo->al->toDateString()];
    $vendite = $perAliquota->where('tipo', \App\Models\Movimento::TIPO_ENTRATA);
    $acquisti = $perAliquota->where('tipo', \App\Models\Movimento::TIPO_USCITA);
    $esito = fn (float $saldo) => $saldo > 0 ? 'A debito' : ($saldo < 0 ? 'A credito' : 'In pareggio');
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-percent me-2"></i>Riepilogo IVA</h1>
        <p class="text-muted mb-0">IVA sulle entrate e sulle uscite commerciali della prima nota, per periodo e per aliquota.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('riepilogo-iva.export', $periodo + ['per' => $per]) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>CSV</a>
        <a href="{{ route('prima-nota.index') }}" class="btn btn-outline-secondary"><i class="bi bi-journal-text me-1"></i>Prima nota</a>
        <a href="{{ route('categorie-movimento.index') }}" class="btn btn-outline-secondary"><i class="bi bi-tags me-1"></i>Categorie e IVA</a>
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
    <div class="col-6 col-md-3">
        <label class="form-label small mb-1" for="per">Saldo per</label>
        <select class="form-select form-select-sm" id="per" name="per">
            <option value="trimestre" @selected($per === 'trimestre')>Trimestre</option>
            <option value="mese" @selected($per === 'mese')>Mese</option>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Aggiorna</button>
    </div>
</form>

<div class="alert alert-warning small" data-avviso-regime>
    <i class="bi bi-exclamation-triangle me-1"></i>
    <strong>Riepilogo di controllo, da far verificare al consulente.</strong>
    Il saldo presuppone il regime IVA ordinario (IVA delle vendite meno IVA detraibile degli acquisti) e non sostituisce la liquidazione periodica.
    Molte ASD e SSD applicano il regime forfettario della legge 398/1991, in cui l'IVA si versa in misura forfettaria e quella sugli acquisti non si detrae:
    in quel caso il saldo qui sotto non vale e il calcolo va fatto con il commercialista.
</div>

@unless ($ivaApplicabile)
    <div class="alert alert-info small" data-avviso-iva-spenta>
        <i class="bi bi-info-circle me-1"></i>
        Lo scorporo dell'IVA è spento: i nuovi movimenti commerciali non registrano imponibile e imposta.
        Si attiva in
        @if (auth()->user()?->isSuperAdmin() || auth()->user()?->isAdminAssociazione())
            <a href="{{ route('configurazioni.index', ['section' => 'asd']) }}">Configurazioni › ASD/SSD › Ricevute e fisco</a> (serve la partita IVA).
        @else
            Configurazioni › ASD/SSD › Ricevute e fisco, da un amministratore (serve la partita IVA).
        @endif
    </div>
@endunless

@if ($senzaIva > 0)
    <div class="alert alert-light border small" data-commerciali-senza-iva>
        <i class="bi bi-info-circle me-1"></i>
        {{ $senzaIva === 1 ? '1 movimento commerciale del periodo non ha' : $senzaIva.' movimenti commerciali del periodo non hanno' }}
        l'IVA calcolata (registrati con lo scorporo spento) e non entrano nel riepilogo.
    </div>
@endif

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">IVA sulle vendite</div>
            <div class="fs-5 fw-semibold" data-iva-vendite>{{ $euro($saldo['iva_vendite']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">IVA detraibile sugli acquisti</div>
            <div class="fs-5 fw-semibold" data-iva-detraibile>{{ $euro($saldo['iva_detraibile']) }}</div>
            @if ($saldo['iva_indetraibile'] != 0)
                <div class="small text-muted">Indetraibile: {{ $euro($saldo['iva_indetraibile']) }}</div>
            @endif
        </div></div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Saldo IVA del periodo</div>
            <div class="fs-5 fw-semibold {{ $saldo['saldo'] > 0 ? 'text-danger' : 'text-success' }}" data-saldo-iva>{{ $euro($saldo['saldo']) }}</div>
            <div class="small text-muted">{{ $esito($saldo['saldo']) }}: IVA delle vendite meno IVA detraibile degli acquisti.</div>
        </div></div>
    </div>
</div>

<h2 class="h5">Saldo per {{ $per === 'mese' ? 'mese' : 'trimestre' }}</h2>
<div class="table-responsive mb-4">
    <table class="table table-sm table-hover align-middle" data-saldo-per-periodo>
        <thead>
            <tr>
                <th>Periodo</th>
                <th class="text-end">IVA vendite</th>
                <th class="text-end">IVA acquisti</th>
                <th class="text-end">di cui detraibile</th>
                <th class="text-end">Saldo</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($perPeriodo as $riga)
                <tr>
                    <td>{{ $riga['etichetta'] }}</td>
                    <td class="text-end text-nowrap">{{ $euro($riga['iva_vendite']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($riga['iva_acquisti']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($riga['iva_detraibile']) }}</td>
                    <td class="text-end text-nowrap fw-semibold">{{ $euro($riga['saldo']) }}</td>
                    <td class="small text-muted">{{ $esito($riga['saldo']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@foreach (['Vendite (entrate commerciali)' => $vendite, 'Acquisti (uscite commerciali)' => $acquisti] as $titolo => $gruppi)
    <h2 class="h5 mt-2">{{ $titolo }}</h2>
    @if ($gruppi->isEmpty())
        <p class="text-muted small mb-4">Nessun movimento commerciale con IVA nel periodo.</p>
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
                            <td title="{{ $gruppo['natura_iva'] ? (\App\Settings\AsdFiscoSettings::NATURE_IVA[$gruppo['natura_iva']] ?? '') : '' }}">{{ $gruppo['trattamento'] }}</td>
                            <td class="text-end">{{ $gruppo['numero'] }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['lordo']) }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['imponibile']) }}</td>
                            <td class="text-end text-nowrap">{{ $euro($gruppo['imposta']) }}</td>
                            @if ($sonoAcquisti)
                                <td class="text-end text-nowrap">{{ $euro($gruppo['imposta_detraibile']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endforeach
@endsection
