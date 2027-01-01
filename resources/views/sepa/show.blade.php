@extends('layouts.app')

@section('title', 'Distinta SEPA')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))
@php($superati = $distinta->esito_il === null ? $addebiti->filter(fn ($a) => $a->daTogliere() !== null) : collect())
@php($aperta = $distinta->esito_il === null && ! $distinta->addebito_il->gt(\App\Support\OraItaliana::oggi()))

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
<p>{{ $addebiti->count() }} addebiti, totale {{ $distinta->totaleScritto() }}.</p>
@if ($superati->isNotEmpty() && $distinta->addebito_il->gt(\App\Support\OraItaliana::oggi()))
    <div class="alert alert-warning">
        <p class="mb-1">Questi addebiti non vanno più mandati:</p>
        <ul class="mb-2">@foreach ($superati as $addebito)<li>{{ $addebito->descrizione }}: {{ $addebito->daTogliere() }}</li>@endforeach</ul>
        <p class="mb-2">Se hai già caricato il file in banca, non toglierli: chiedi alla banca di revocarli e segna l'esito dopo la data.</p>
        @can('update', $distinta)<form method="POST" action="{{ route('sepa.togli', $distinta) }}">@csrf<button type="submit" class="btn btn-sm btn-warning">Togli dalla distinta</button></form>@endcan
    </div>
@endif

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
                        <td>{{ \App\Models\AddebitoSepa::ESITI[$addebito->esito] ?? $addebito->esito }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($aperta)
        @can('update', $distinta)
            <p class="small text-muted">Segna gli addebiti tornati insoluti e registra: le altre quote risultano pagate. Il socio può chiedere il rimborso alla sua banca fino a 8 settimane dopo: in quel caso lo registri da questa pagina.</p>
            <button type="submit" class="btn btn-success">Registra esito</button>
        @endcan
    @endif
</form>
@can('update', $distinta)
    @if (($contestabili = $addebiti->filter->isContestabile())->isNotEmpty())
        <details class="mt-3">
            <summary>Un socio si è fatto restituire l'addebito</summary>
            <p class="small text-muted mt-2">La quota torna da pagare, la ricevuta si annulla e in prima nota si aggiunge l'uscita.</p>
            @foreach ($contestabili as $addebito)
                <form method="POST" action="{{ route('sepa.contesta', $addebito) }}" class="row g-2 align-items-end mb-2" data-conferma="Registrare la restituzione?">
                    @csrf
                    <div class="col-12 col-md-5">{{ $addebito->descrizione }}, {{ $euro($addebito->importo) }}</div>
                    <div class="col-auto"><label class="form-label small mb-1" for="data-{{ $addebito->id }}">Restituito il</label><input type="date" class="form-control form-control-sm" id="data-{{ $addebito->id }}" name="data" min="{{ $distinta->addebito_il->toDateString() }}" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" required></div>
                    <div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-danger">Registra restituzione</button></div>
                </form>
            @endforeach
        </details>
    @endif
@endcan
@if ($distinta->esito_il === null)
    @can('delete', $distinta)
        <form method="POST" action="{{ route('sepa.destroy', $distinta) }}" class="mt-3" data-conferma="Eliminare la distinta?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina distinta</button></form>
    @endcan
@endif
@endsection
