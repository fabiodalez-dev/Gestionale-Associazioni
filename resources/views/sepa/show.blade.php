@extends('layouts.app')

@section('title', 'Distinta SEPA')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))
@php($aperta = $distinta->esito_il === null && ! $distinta->addebito_il->isFuture())

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Addebito del {{ $distinta->addebito_il->format('d/m/Y') }}</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('sepa.index') }}" class="btn btn-outline-secondary">Tutte le distinte</a>
        @can('update', $distinta)
            <a href="{{ route('sepa.file', $distinta) }}" class="btn btn-primary"><i class="bi bi-filetype-xml me-1"></i>Scarica il file</a>
        @endcan
    </div>
</div>
<p>{{ $addebiti->count() }} addebiti, totale {{ $euro($distinta->totale) }}.</p>

<form method="POST" action="{{ route('sepa.esito', $distinta) }}" data-conferma="Registrare l'esito? Le quote non segnate risulteranno pagate.">
    @csrf
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr>@if ($aperta)<th>Insoluto</th>@endif<th>Quota</th><th>Conto</th><th class="text-end">Importo</th><th>Esito</th></tr></thead>
            <tbody>
                @foreach ($addebiti as $addebito)
                    <tr>
                        @if ($aperta)<td><input type="checkbox" class="form-check-input" name="insoluti[]" value="{{ $addebito->id }}" id="a-{{ $addebito->id }}"></td>@endif
                        <td><label for="a-{{ $addebito->id }}">{{ $addebito->descrizione }}</label></td>
                        <td class="text-nowrap">{{ $addebito->mandato?->ibanMascherato() }}</td>
                        <td class="text-end text-nowrap">{{ $euro($addebito->importo) }}</td>
                        <td>{{ ['in_corso' => 'In corso', 'incassato' => 'Incassato', 'insoluto' => 'Insoluto'][$addebito->esito] ?? $addebito->esito }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($aperta)
        @can('update', $distinta)
            <p class="small text-muted">Segna gli addebiti tornati insoluti e registra: le altre quote risultano pagate. Il socio può chiedere il rimborso alla sua banca fino a 8 settimane dopo.</p>
            <button type="submit" class="btn btn-success">Registra esito</button>
        @endcan
    @endif
</form>
@if ($distinta->esito_il === null)
    @can('delete', $distinta)
        <form method="POST" action="{{ route('sepa.destroy', $distinta) }}" class="mt-3" data-conferma="Eliminare la distinta?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina distinta</button></form>
    @endcan
@endif
@endsection
