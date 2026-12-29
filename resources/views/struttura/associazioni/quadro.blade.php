@extends('layouts.app')

@section('title', 'Quadro delle associazioni')

@section('content')
<div class="page-head">
    <div>
        <div class="crumb"><a href="{{ route('associazioni.index') }}">Associazioni</a> / <span>Quadro</span></div>
        <h1>Quadro delle associazioni</h1>
    </div>
    <div class="actions"><a href="{{ route('associazioni.quadro.csv', array_filter(['tag' => $scelto?->id])) }}" class="btn btn-outline-secondary"><i class="bi bi-download"></i>Scarica CSV</a></div>
</div>
@if ($tag->isNotEmpty())
    <form method="GET" class="row g-2 mb-3">
        <div class="col-sm-auto"><label class="visually-hidden" for="tag">Tag</label><select class="form-select" id="tag" name="tag"><option value="">Tutte le associazioni</option>@foreach ($tag as $t)<option value="{{ $t->id }}" @selected($scelto?->is($t))>{{ $t->nome }}</option>@endforeach</select></div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra</button></div>
    </form>
@endif
@if ($righe->isEmpty())
    <p class="text-muted">Nessuna associazione attiva{{ $scelto ? ' con questo tag' : '' }}.</p>
@else
<p class="text-muted">Dal numero si entra nell'associazione.</p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Quadro delle associazioni">
    <table class="table align-middle">
        <thead><tr><th scope="col">Associazione</th>@foreach (\App\Services\Struttura\QuadroAssociazioni::VOCI as [$titolo])<th scope="col" class="text-end text-wrap">{{ $titolo }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($righe as ['associazione' => $a, 'numeri' => $numeri])
                <tr>
                    <th scope="row" class="text-break">{{ $a->nome }}</th>
                    @foreach (\App\Services\Struttura\QuadroAssociazioni::VOCI as $voce => [$titolo, $rotta, $problema])
                        <td class="text-end">
                            <form method="POST" action="{{ route('tenant.switch') }}">
                                @csrf
                                <input type="hidden" name="associazione_id" value="{{ $a->id }}">
                                <input type="hidden" name="verso" value="{{ $voce }}">
                                <button type="submit" class="btn btn-link p-1 {{ $problema && $numeri[$voce] > 0 ? 'text-danger fw-bold' : '' }}" aria-label="{{ $a->nome }}, {{ $titolo }}: {{ $numeri[$voce] }}">{{ $numeri[$voce] }}</button>
                            </form>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row">Totale</th>@foreach ($totali as $n)<td class="text-end fw-bold">{{ $n }}</td>@endforeach</tr></tfoot>
    </table>
</div>
@endif
@endsection
