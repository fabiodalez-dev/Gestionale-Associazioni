@extends('layouts.app')

@section('title', 'Preventivo '.$calendario->etichetta($anno))

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
    $totali = ['entrata' => [0.0, 0.0], 'uscita' => [0.0, 0.0]];
    $puo = auth()->user()->can('create', \App\Models\VocePreventivo::class);
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-clipboard-data me-2"></i>Preventivo {{ $calendario->etichetta($anno) }}</h1>
    <div class="d-flex gap-2 flex-wrap">
        <form method="GET"><label class="visually-hidden" for="anno">Anno</label><select class="form-select" id="anno" name="anno" data-invio-automatico>@foreach (range($calendario->corrente() + 1, $calendario->corrente() - 5) as $a)<option value="{{ $a }}" @selected($a === $anno)>{{ $calendario->etichetta($a) }}</option>@endforeach</select></form>
        @if ($puo && $conPrecedente)
            <form method="POST" action="{{ route('preventivo.copia') }}">@csrf<input type="hidden" name="anno" value="{{ $anno }}"><button type="submit" class="btn btn-outline-secondary">Copia dal {{ $calendario->etichetta($anno - 1) }}</button></form>
        @endif
    </div>
</div>
<form method="POST" action="{{ route('preventivo.update') }}">
    @csrf
    @method('PUT')
    <input type="hidden" name="anno" value="{{ $anno }}">
    @foreach (['entrata' => 'Entrate', 'uscita' => 'Uscite'] as $tipo => $titolo)
        <h2 class="h5">{{ $titolo }}</h2>
        <div class="table-responsive mb-3"><table class="table align-middle">
            <thead><tr><th>Categoria</th><th class="text-end">Previsto</th><th class="text-end">Reale</th><th class="text-end">Differenza</th></tr></thead>
            <tbody>
                @foreach ($categorie[$tipo] ?? [] as $categoria)
                    @php
                        $previsto = $voci[$categoria->id]->importo ?? null;
                        $reale = $consuntivo[$tipo.'|'.$categoria->id] ?? 0.0;
                        $totali[$tipo][0] += (float) $previsto;
                        $totali[$tipo][1] += $reale;
                    @endphp
                    <tr>
                        <td><label for="c-{{ $categoria->id }}">{{ $categoria->nome }}</label></td>
                        <td class="text-end">@if ($puo)<input type="number" step="0.01" min="0" class="form-control form-control-sm text-end ms-auto" style="width: 8rem" id="c-{{ $categoria->id }}" name="importi[{{ $categoria->id }}]" value="{{ old('importi.'.$categoria->id, $previsto) }}">@else{{ $previsto !== null ? $euro($previsto) : '' }}@endif</td>
                        <td class="text-end text-nowrap">{{ $euro($reale) }}</td>
                        <td class="text-end text-nowrap">{{ $previsto !== null ? $euro($reale - (float) $previsto) : '' }}</td>
                    </tr>
                @endforeach
                @php
                    $senza = $consuntivo[$tipo.'|'] ?? 0.0;
                    $totali[$tipo][1] += $senza;
                @endphp
                @if ($senza > 0)<tr><td>Senza categoria</td><td></td><td class="text-end text-nowrap">{{ $euro($senza) }}</td><td></td></tr>@endif
                <tr class="fw-bold"><td>Totale</td><td class="text-end text-nowrap">{{ $euro($totali[$tipo][0]) }}</td><td class="text-end text-nowrap">{{ $euro($totali[$tipo][1]) }}</td><td class="text-end text-nowrap">{{ $euro($totali[$tipo][1] - $totali[$tipo][0]) }}</td></tr>
            </tbody>
        </table></div>
    @endforeach
    <p class="fw-bold">Risultato previsto {{ $euro($totali['entrata'][0] - $totali['uscita'][0]) }}, reale {{ $euro($totali['entrata'][1] - $totali['uscita'][1]) }}.</p>
    @if ($puo)<button type="submit" class="btn btn-primary">Salva preventivo</button>@endif
</form>
@endsection
