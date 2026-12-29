@extends('layouts.app')

@section('title', $attrezzatura->nome.' - '.session('app_name', config('app.name')))

@php
    $etichetteStato = [
        \App\Models\Attrezzatura::STATO_BUONO => ['Buono', 'success'],
        \App\Models\Attrezzatura::STATO_DA_RIPARARE => ['Da riparare', 'warning'],
        \App\Models\Attrezzatura::STATO_FUORI_USO => ['Fuori uso (fermo)', 'danger'],
        \App\Models\Attrezzatura::STATO_PERSO => ['Perso', 'dark'],
    ];
    [$statoLabel, $statoColor] = $etichetteStato[$attrezzatura->stato] ?? [$attrezzatura->stato, 'secondary'];
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-box-seam me-2"></i>{{ $attrezzatura->nome }}</h1>
            <p class="text-muted mb-0">
                <code>{{ $attrezzatura->codice_inventario ?: 'senza codice' }}</code>
                · <span class="badge bg-{{ $statoColor }}">{{ $statoLabel }}</span>
                @if ($attrezzatura->categoria) · {{ $attrezzatura->categoria }}@endif
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('attrezzature.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Inventario</a>
            <form method="POST" action="{{ route('attrezzature.etichette') }}" target="_blank" class="d-flex gap-2">
                @csrf
                <input type="hidden" name="ids[]" value="{{ $attrezzatura->id }}">
                <select name="formato" class="form-select" aria-label="Formato del foglio">
                    @foreach ($formati as $codice => $descrizione)
                        <option value="{{ $codice }}">{{ $descrizione }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-primary text-nowrap"><i class="bi bi-printer me-1"></i>Stampa etichetta</button>
            </form>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-4">Quantità</dt>
                        <dd class="col-sm-8">{{ $attrezzatura->quantita }} ({{ $inPrestito }} in prestito, {{ $disponibili }} disponibili)</dd>
                        <dt class="col-sm-4">Ubicazione</dt>
                        <dd class="col-sm-8">{{ $attrezzatura->spazio?->nome ?: ($attrezzatura->ubicazione ?: '-') }}</dd>
                        @if ($attrezzatura->spazio && $attrezzatura->ubicazione)
                            <dt class="col-sm-4">Dettaglio</dt>
                            <dd class="col-sm-8">{{ $attrezzatura->ubicazione }}</dd>
                        @endif
                        <dt class="col-sm-4">Valore unitario</dt>
                        <dd class="col-sm-8">{{ $attrezzatura->valore_unitario !== null ? '€ '.number_format((float) $attrezzatura->valore_unitario, 2, ',', '.') : '-' }}</dd>
                        @if ($attrezzatura->descrizione)
                            <dt class="col-sm-4">Descrizione</dt>
                            <dd class="col-sm-8">{{ $attrezzatura->descrizione }}</dd>
                        @endif
                    </dl>
                    @if ($attrezzatura->fermo())
                        <p class="alert alert-warning mt-3 mb-0">Il bene è fermo: non si presta.{{ $inPrestito > 0 ? ' I pezzi già in prestito rientrano come sempre.' : '' }}</p>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card">
                <div class="card-header"><i class="bi bi-upc me-1"></i>Etichetta</div>
                <div class="card-body text-center">
                    @if ($barcodeSvg !== null)
                        <div class="mx-auto mb-2" style="max-width: 280px; height: 60px">{!! $barcodeSvg !!}</div>
                    @endif
                    <div class="font-monospace mb-3">{{ $attrezzatura->codice_inventario }}</div>
                    <div class="mx-auto" style="width: 140px">{!! $qrSvg !!}</div>
                    <p class="small text-muted mt-2 mb-0">Il QR apre questa scheda; il codice a barre si legge con il lettore USB durante le revisioni inventariali.</p>
                </div>
            </div>
        </div>
    </div>

    @include('spazi-risorse.attrezzature._foto')
    @include('spazi-risorse.attrezzature._mezzo')
    @include('spazi-risorse.attrezzature._controlli')
    @include('spazi-risorse.attrezzature._interventi')
@endsection
