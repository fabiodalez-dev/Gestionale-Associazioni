@extends('layouts.app')

@section('title', 'Compenso - '.session('app_name', config('app.name')))

@section('content')
@php
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $numero = fn ($valore) => number_format((float) $valore, 2, ',', '.');
    $istruttore = $compenso->istruttore;
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-start pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <div class="small text-muted">
            <a href="{{ route('compensi-istruttori.index', ['anno' => ($compenso->data_pagamento ?? $compenso->periodo_al)->year]) }}">Compensi</a>
            @if ($istruttore && ! $istruttore->trashed() && auth()->user()->can('view', $istruttore))
                · <a href="{{ route('istruttori.show', $istruttore) }}">{{ $istruttore->nome_completo }}</a>
            @endif
        </div>
        <h1 class="h2 mb-1">Compenso {{ $compenso->periodo_dal->format('d/m/Y') }} – {{ $compenso->periodo_al->format('d/m/Y') }}</h1>
        <div class="text-muted">
            {{ $istruttore?->nome_completo ?? '—' }}
            @if ($compenso->isPagato())
                <span class="badge bg-success ms-1">Pagato il {{ $compenso->data_pagamento->format('d/m/Y') }}</span>
            @else
                <span class="badge bg-warning ms-1">Da pagare</span>
            @endif
        </div>
    </div>
    @if (! $compenso->isPagato())
        @can('delete', $compenso)
            <form method="POST" action="{{ route('compensi-istruttori.destroy', $compenso) }}" data-conferma="Eliminare il compenso? Le sue ore tornano da liquidare.">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
            </form>
        @endcan
    @endif
</div>

<dl class="row mb-4">
    <dt class="col-sm-3">Ore</dt>
    <dd class="col-sm-9">{{ $numero($compenso->ore_totali) }} · {{ $euro($compenso->importo_ore) }}</dd>
    @if ($compenso->base_percentuale !== null)
        <dt class="col-sm-3">Percentuale</dt>
        <dd class="col-sm-9">{{ $euro($compenso->importo_percentuale) }} su {{ $euro($compenso->base_percentuale) }} di quote dei corsi pagate nel periodo</dd>
    @endif
    <dt class="col-sm-3">Totale</dt>
    <dd class="col-sm-9 fw-semibold">{{ $euro($compenso->importo_totale) }}</dd>
    @if ($compenso->isPagato())
        <dt class="col-sm-3">Metodo</dt>
        <dd class="col-sm-9">{{ $compenso->etichettaMetodo() ?? '—' }}</dd>
        <dt class="col-sm-3">Prima nota</dt>
        <dd class="col-sm-9">
            @if ($compenso->movimento)
                Uscita del {{ $compenso->movimento->data->format('d/m/Y') }} di {{ $euro($compenso->movimento->importo) }}
                @can('viewAny', \App\Models\Movimento::class)
                    · <a href="{{ route('prima-nota.index') }}">vai alla prima nota</a>
                @endcan
            @else
                —
            @endif
        </dd>
    @endif
    @if ($compenso->note)
        <dt class="col-sm-3">Note</dt>
        <dd class="col-sm-9">{{ $compenso->note }}</dd>
    @endif
</dl>

@can('update', $compenso)
    @if ($compenso->isPagato())
        <form method="POST" action="{{ route('compensi-istruttori.pagamento.destroy', $compenso) }}" class="mb-4" data-conferma="Annullare il pagamento? L'uscita in prima nota viene eliminata, con i giustificativi allegati a quella riga.">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-secondary">Annulla il pagamento</button>
        </form>
    @else
        <form method="POST" action="{{ route('compensi-istruttori.pagamento', $compenso) }}" class="row g-2 align-items-end border rounded p-3 mb-4">
            @csrf
            <div class="col-md-4">
                <label class="form-label" for="pagamento-data">Data di pagamento</label>
                <input type="date" class="form-control @error('data_pagamento') is-invalid @enderror" id="pagamento-data" name="data_pagamento" required value="{{ old('data_pagamento', \App\Support\OraItaliana::oggi()->toDateString()) }}">
                @error('data_pagamento')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="pagamento-metodo">Metodo</label>
                <select class="form-select @error('metodo') is-invalid @enderror" id="pagamento-metodo" name="metodo">
                    @foreach (\App\Models\CompensoIstruttore::METODI as $valore => $etichetta)
                        <option value="{{ $valore }}" @selected(old('metodo', 'bonifico') === $valore)>{{ $etichetta }}</option>
                    @endforeach
                </select>
                @error('metodo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary w-100">Registra il pagamento</button>
            </div>
            <div class="col-12 form-text mt-0">Il pagamento registra un'uscita in prima nota (categoria «Compensi istruttori»).</div>
        </form>
    @endif
@endcan

<h2 class="h5">Ore liquidate <span class="text-muted fw-normal">({{ $compenso->ore->count() }})</span></h2>
@if ($compenso->ore->isEmpty())
    <p class="text-muted">Nessuna ora: compenso solo a percentuale.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Data</th><th>Corso</th><th>Origine</th><th class="text-end">Ore</th><th class="text-end">Tariffa</th><th class="text-end">Importo</th></tr></thead>
            <tbody>
                @foreach ($compenso->ore as $riga)
                    <tr>
                        <td class="text-nowrap">{{ $riga->data->format('d/m/Y') }}</td>
                        <td>{{ $riga->corso->nome ?? '—' }}</td>
                        <td>{{ \App\Models\OraIstruttore::ORIGINI[$riga->origine] ?? $riga->origine }}</td>
                        <td class="text-end">{{ $numero($riga->ore) }}</td>
                        <td class="text-end text-nowrap">{{ $riga->tariffa_applicata !== null ? $euro($riga->tariffa_applicata) : '—' }}</td>
                        <td class="text-end text-nowrap">{{ $euro($riga->importo) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
