@extends('layouts.app')

@section('title', 'Iscritti - '.$centro->nome.' - '.session('app_name', config('app.name')))

@php
    /** @var \App\Models\CentroEstivo $centro */
    /** @var \App\Models\PeriodoCentroEstivo|null $periodo */
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1"><i class="bi bi-people me-2"></i>Iscritti</h1>
            <p class="text-muted mb-0">
                {{ $centro->nome }} {{ $centro->anno }}
                · {{ $periodo ? $periodo->etichetta : 'tutti i periodi' }}
                @if ($periodo)
                    · {{ count($righe) }} / {{ $periodo->posti }} posti
                @else
                    · {{ count($righe) }} iscritti
                @endif
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('centri-estivi.show', $centro) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>{{ $centro->nome }}</a>
            <a href="{{ route('centri-estivi.iscritti.csv', [$centro, 'periodo' => $periodo?->id]) }}" class="btn btn-outline-primary"><i class="bi bi-filetype-csv me-1"></i>Esporta CSV</a>
        </div>
    </div>

    <form method="GET" action="{{ route('centri-estivi.iscritti', $centro) }}" class="row g-2 align-items-end mb-3">
        <div class="col-8 col-md-4">
            <label class="form-label small mb-1" for="periodo">Periodo</label>
            <select class="form-select form-select-sm" id="periodo" name="periodo">
                <option value="">Tutti i periodi</option>
                @foreach ($periodi as $p)
                    <option value="{{ $p->id }}" @selected($periodo?->id === $p->id)>{{ $p->etichetta }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-4 col-md-2">
            <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Mostra</button>
        </div>
    </form>

    @if ($righe === [])
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-people me-1"></i>Nessun iscritto.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Iscritto</th>
                        <th class="text-center">Età</th>
                        @unless ($periodo)<th>Periodi</th>@endunless
                        <th>Servizi</th>
                        <th>Tutore o referente</th>
                        <th>Telefono</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($righe as $riga)
                        <tr>
                            <td>
                                <span class="fw-semibold">{{ $riga['socio']->cognome }} {{ $riga['socio']->nome }}</span>
                                @if ($riga['iscrizione']->note)
                                    <div class="small text-muted">{{ $riga['iscrizione']->note }}</div>
                                @endif
                            </td>
                            <td class="text-center">{{ $riga['eta'] ?? '—' }}</td>
                            @unless ($periodo)<td>{{ $riga['periodi'] }}</td>@endunless
                            <td>{{ $riga['servizi'] ?: '—' }}</td>
                            <td>{{ $riga['contatto'] ?: '—' }}</td>
                            <td class="text-nowrap">
                                @if ($riga['telefono'] !== '')
                                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', $riga['telefono']) }}">{{ $riga['telefono'] }}</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="small text-muted">L'età è quella all'inizio del periodo. Il referente è il tutore indicato nella scheda del socio oppure, se manca, il capofamiglia del nucleo.</p>
    @endif
@endsection
