@extends('layouts.app')

@section('title', 'Accrediti dei pagamenti online')

@php
    $euro = fn ($v) => number_format((float) $v, 2, ',', '.').' €';
    $nomi = \App\Models\IncassoOnline::GATEWAY;
@endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a href="{{ route('conti.index') }}" class="small">Conti e casse</a>
    <h1 class="h2"><i class="bi bi-bank me-2"></i>Accrediti dei pagamenti online</h1>
    <p class="text-muted mb-0">Quando arriva in banca un versamento di Stripe, PayPal o Satispay, scegli gli incassi che contiene.</p>
</div>

@foreach ($gruppi as $righe)
    @php $conto = $righe->first()->movimento?->conto; $gateway = $righe->first()->gateway; $n = $loop->index; @endphp
    <form method="POST" action="{{ route('conti.accrediti.store') }}" class="card mb-4">
        @csrf
        <div class="card-header">{{ $nomi[$gateway] }}{{ $conto ? ', conto '.$conto->nome : '' }}</div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th></th><th>Data</th><th>Incasso</th><th class="text-end">Lordo</th><th class="text-end">Commissione</th></tr></thead>
            <tbody>
                @foreach ($righe as $incasso)
                    <tr>
                        <td><input type="checkbox" class="form-check-input" name="incassi[]" value="{{ $incasso->id }}" id="incasso_{{ $incasso->id }}" @disabled($conto === null)></td>
                        <td>{{ $incasso->data->format('d/m/Y') }}</td><td><label for="incasso_{{ $incasso->id }}">{{ $incasso->movimento?->descrizione }}</label></td>
                        <td class="text-end">{{ $euro($incasso->lordo) }}</td><td class="text-end">{{ $incasso->commissione === null ? 'non nota' : $euro($incasso->commissione) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        @if ($conto === null)
            <div class="card-footer small">Prima crea in <a href="{{ route('conti.index') }}">Conti e casse</a> un conto «Pagamenti online» con il metodo <code>{{ $gateway }}</code> e assegnagli questi movimenti.</div>
        @elsecan('muovi', $conto)
            <input type="hidden" name="da_conto_id" value="{{ $conto->id }}">
            <div class="card-footer row g-2 align-items-end mx-0">
                <div class="col-md-3"><label class="form-label" for="a_{{ $n }}">Arrivato su</label><select class="form-select" id="a_{{ $n }}" name="a_conto_id" required>@foreach ($conti->where('id', '!=', $conto->id) as $arrivo)<option value="{{ $arrivo->id }}">{{ $arrivo->nome }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="data_{{ $n }}">Il</label><input type="date" class="form-control" id="data_{{ $n }}" name="data" required max="{{ now('Europe/Rome')->toDateString() }}"></div>
                <div class="col-md-2"><label class="form-label" for="importo_{{ $n }}">Importo accreditato</label><input type="number" class="form-control" id="importo_{{ $n }}" name="importo" step="0.01" min="0.01" required></div>
                <div class="col-md-2"><label class="form-label" for="trattenuto_{{ $n }}">Trattenuto o lasciato</label><input type="number" class="form-control" id="trattenuto_{{ $n }}" name="trattenuto" step="0.01" min="0"></div>
                <div class="col-md-2"><label class="form-label" for="residuo_{{ $n }}">Residuo di prima</label><input type="number" class="form-control" id="residuo_{{ $n }}" name="residuo" step="0.01" min="0"></div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Registra l'accredito</button></div>
                <div class="col-12 small text-muted">Se una commissione non è nota, si ricava dalla differenza e va in prima nota. «Trattenuto o lasciato» sono i rimborsi tolti dal gateway e i soldi che non hai ancora prelevato; quando li prelevi scrivili in «Residuo di prima».</div>
            </div>
        @endif
    </form>
@endforeach
@if ($gruppi->isEmpty())
    <div class="alert alert-info">{{ $regole->attive ? 'Nessun incasso in attesa di accredito.' : 'Accendi le commissioni qui sotto per seguire gli incassi online.' }}</div>
@endif

@if ($fatti->isNotEmpty())
    <div class="card mb-4"><div class="card-header">Ultimi accrediti</div>
        <div class="table-responsive"><table class="table mb-0">
            <thead><tr><th>Data</th><th>Accredito</th><th>Conto</th><th class="text-end">Lordo</th><th class="text-end">Commissioni</th><th class="text-end">Accreditato</th></tr></thead>
            <tbody>
                @foreach ($fatti as $righe)
                    @php $giroconto = $righe->first()->giroconto; @endphp
                    <tr><td>{{ $giroconto?->data->format('d/m/Y') }}</td><td>{{ $giroconto?->descrizione }}</td><td>{{ $giroconto?->a?->nome }}</td><td class="text-end">{{ $euro($righe->sum('lordo')) }}</td><td class="text-end">{{ $euro($righe->sum('commissione')) }}</td><td class="text-end">{{ $euro($giroconto?->importo) }}</td></tr>
                @endforeach
            </tbody>
        </table></div>
        <div class="card-footer small text-muted">Per correggere un accredito elimina il suo giroconto dalla pagina del conto: gli incassi tornano fra quelli in attesa.</div>
    </div>
@endif

@can('create', \App\Models\Conto::class)
<div class="card mb-4"><div class="card-header">Commissioni</div>
    <form method="POST" action="{{ route('conti.accrediti.regole') }}" class="card-body row g-3 align-items-end">
        @csrf @method('PUT')
        <div class="col-md-6"><div class="form-check form-switch"><input type="hidden" name="attive" value="0"><input type="checkbox" class="form-check-input" id="attive" name="attive" value="1" @checked(old('attive', $regole->attive))><label class="form-check-label" for="attive">Registra le commissioni in prima nota</label></div></div>
        <div class="col-md-3"><label class="form-label" for="dal">Per gli incassi dal</label><input type="date" class="form-control" id="dal" name="dal" max="{{ now('Europe/Rome')->toDateString() }}" value="{{ old('dal', $regole->dal) }}"></div>
        <div class="col-md-3"><button type="submit" class="btn btn-outline-primary w-100">Salva</button></div>
        <div class="col-12 small text-muted">Stripe e PayPal comunicano la commissione di ogni pagamento. Satispay no: si ricava dall'accredito.</div>
    </form>
</div>
@endcan
@endsection
