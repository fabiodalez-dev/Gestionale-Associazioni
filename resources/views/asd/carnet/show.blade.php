@extends('layouts.app')

@section('title', 'Carnet '.$carnet->nome.' - '.session('app_name', config('app.name')))

@section('content')
@php
    $puoModificare = auth()->user()?->can('update', $carnet) ?? false;
    $annullato = $carnet->stato === \App\Models\Carnet::STATO_ANNULLATO;
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-start pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <div class="small text-muted"><a href="{{ route('carnet.index') }}">Carnet</a></div>
        <h1 class="h2 mb-1">{{ $carnet->nome }} @include('asd.carnet._badge', ['carnet' => $carnet])</h1>
        <div class="text-muted">
            @if ($carnet->socio)
                <a href="{{ route('soci.show', [$carnet->socio, 'tab' => 'sport']) }}">{{ $carnet->socio->cognome }} {{ $carnet->socio->nome }}</a> · n. {{ $carnet->socio->numero_socio }}
            @endif
            @if ($carnet->corso) · {{ $carnet->corso->nome }} @else · tutti i corsi @endif
        </div>
    </div>
    @can('delete', $carnet)
        @unless ($annullato)
            <form method="POST" action="{{ route('carnet.annulla', $carnet) }}" data-conferma="Annullare il carnet? Non scalerà più ingressi.">
                @csrf
                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Annulla carnet</button>
            </form>
        @endunless
    @endcan
</div>

<dl class="row mb-4">
    <dt class="col-sm-3">Ingressi residui</dt>
    <dd class="col-sm-9"><strong>{{ $carnet->ingressi_residui }}</strong> su {{ $carnet->ingressi_totali }}</dd>
    <dt class="col-sm-3">Acquisto</dt>
    <dd class="col-sm-9">{{ $carnet->data_acquisto?->format('d/m/Y') }}</dd>
    <dt class="col-sm-3">Scadenza</dt>
    <dd class="col-sm-9">{{ $carnet->data_scadenza?->format('d/m/Y') ?? 'Nessuna' }}</dd>
    @can('viewAny', \App\Models\Quota::class)
    <dt class="col-sm-3">Quota</dt>
    <dd class="col-sm-9">
        @if ($carnet->quota)
            € {{ number_format((float) $carnet->quota->importo, 2, ',', '.') }}
            <span class="badge {{ $carnet->quota->isPagata() ? 'bg-success' : 'bg-warning' }} ms-1">{{ $carnet->quota->isPagata() ? 'Pagata il '.$carnet->quota->data_pagamento?->format('d/m/Y') : 'Da pagare' }}</span>
        @else
            —
        @endif
    </dd>
    @endcan
</dl>

@if ($puoModificare && ! $annullato)
    <form method="POST" action="{{ route('carnet.rettifica', $carnet) }}" class="row g-2 align-items-end mb-4">
        @csrf
        <div class="col-auto">
            <label class="form-label" for="rettifica-quantita">Rettifica ingressi</label>
            <input type="number" class="form-control @error('quantita') is-invalid @enderror" id="rettifica-quantita" name="quantita" min="-1000" max="1000" required value="{{ old('quantita') }}" placeholder="es. 1 o -1">
            @error('quantita')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-5">
            <label class="form-label" for="rettifica-nota">Motivo</label>
            <input type="text" class="form-control @error('nota') is-invalid @enderror" id="rettifica-nota" name="nota" maxlength="255" required value="{{ old('nota') }}">
            @error('nota')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-primary">Rettifica</button>
        </div>
    </form>
@endif

<h2 class="h5">Movimenti</h2>
<div class="table-responsive">
    <table class="table table-sm align-middle">
        <thead>
            <tr>
                <th>Data</th>
                <th>Movimento</th>
                <th class="text-end">Ingressi</th>
                <th>Lezione</th>
                <th>Operatore</th>
                <th class="text-end"></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($movimenti as $movimento)
                <tr>
                    <td class="text-nowrap">{{ \App\Support\OraItaliana::di($movimento->created_at)?->format('d/m/Y H:i') }}</td>
                    <td>
                        {{ $movimento->etichettaTipo() }}
                        @if ($movimento->nota)<div class="small text-muted">{{ $movimento->nota }}</div>@endif
                    </td>
                    <td class="text-end">{{ $movimento->quantita > 0 ? '+'.$movimento->quantita : $movimento->quantita }}</td>
                    <td>
                        @if ($movimento->evento)
                            {{ $movimento->evento->titolo }} · {{ $movimento->evento->data_evento?->format('d/m/Y') }}
                        @elseif ($movimento->presenza_sede_id)
                            Ingresso in sede
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $movimento->operatore?->nome_completo ?? '—' }}</td>
                    <td class="text-end">
                        @if ($puoModificare && ! $annullato && $movimento->tipo === \App\Models\CarnetMovimento::TIPO_SCALO)
                            @if ($movimento->storno)
                                <span class="badge bg-light text-dark border">Restituito</span>
                            @else
                                <form method="POST" action="{{ route('carnet.storno', [$carnet, $movimento]) }}" data-conferma="Restituire l'ingresso al carnet?">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Restituisci</button>
                                </form>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
