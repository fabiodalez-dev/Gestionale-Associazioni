@extends('layouts.app')

@section('title', 'Fatture ricevute')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="pt-3 pb-2 mb-3">
    <h1 class="h2"><i class="bi bi-receipt me-2"></i>Fatture</h1>
    <p class="text-muted mb-0">Fatture dei fornitori, dal file XML o a mano. Il pagamento entra in prima nota.</p>
</div>

@include('fatture._schede')

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <form method="GET" class="d-flex gap-2">
        <label class="visually-hidden" for="anno">Anno</label>
        <input type="number" class="form-control" id="anno" name="anno" min="2000" max="2100" value="{{ $anno }}">
        <button type="submit" class="btn btn-outline-primary text-nowrap">Mostra anno</button>
    </form>
    <a href="{{ route('fatture-ricevute.index', $daPagare ? [] : ['da_pagare' => 1]) }}" class="btn {{ $daPagare ? 'btn-primary' : 'btn-outline-primary' }}">Da pagare: {{ $euro($totaleDaPagare) }}</a>
</div>

<div class="table-responsive mb-4">
    <table class="table table-hover align-middle">
        <thead><tr><th>Fornitore</th><th>Numero</th><th>Data</th><th>Scadenza</th><th class="text-end">Totale</th><th>Stato</th><th></th></tr></thead>
        <tbody>
            @forelse ($fatture as $fattura)
                @php($noti = $fattura->ibanNoti())
                @php($avvisi = $fattura->avvisiPagamento(noti: $noti))
                <tr>
                    <td>{{ $fattura->fornitore }}<div class="small text-muted">{{ \Illuminate\Support\Str::limit((string) $fattura->descrizione, 80) }}</div></td>
                    <td>{{ $fattura->numero }}@if ($fattura->isNotaCredito()) <span class="badge text-bg-light border">nota di credito</span>@endif</td>
                    <td>{{ $fattura->data->format('d/m/Y') }}</td>
                    <td @class(['text-danger' => $fattura->pagata_il === null && $fattura->scadenza?->lt(\App\Support\OraItaliana::giorno())])>{{ $fattura->scadenza?->format('d/m/Y') }}</td>
                    <td class="text-end text-nowrap">{{ $euro($fattura->totale) }}@if ((float) $fattura->ritenuta > 0)<div class="small text-muted">ritenuta {{ $euro($fattura->ritenuta) }}<br>da pagare {{ $euro($fattura->daPagare()) }}</div>@endif</td>
                    <td>@if ($fattura->pagata_il)<span class="badge text-bg-success">Pagata il {{ $fattura->pagata_il->format('d/m/Y') }}</span>@else<span class="badge text-bg-warning">Da pagare</span>@if ($avvisi !== []) <i class="bi bi-exclamation-triangle-fill text-danger" role="img" aria-label="Da controllare prima di pagare" title="Da controllare prima di pagare"></i>@endif @endif</td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('allegati.index', ['fatture-ricevute', $fattura->id]) }}" title="Allegati"><i class="bi bi-paperclip"></i>{{ $fattura->media_count ?: '' }}<span class="visually-hidden">Allegati</span></a>
                        @can('update', $fattura)
                            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#f-{{ $fattura->id }}" aria-expanded="false">{{ $fattura->pagata_il ? 'Annulla' : 'Paga o modifica' }}</button>
                        @endcan
                    </td>
                </tr>
                @can('update', $fattura)
                    <tr class="collapse" id="f-{{ $fattura->id }}">
                        <td colspan="7" class="bg-body-tertiary">
                            @if ($fattura->pagata_il)
                                <form method="POST" action="{{ route('fatture-ricevute.annulla', $fattura) }}" data-conferma="Annullare il pagamento? Il movimento esce dalla prima nota, con i giustificativi allegati a quella riga.">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-warning">Annulla il pagamento</button>
                                </form>
                            @elseif ($distinta = $fattura->bonificoInCorso?->distinta)
                                <p class="mb-0">È nella <a href="{{ route('bonifici.show', $distinta) }}">distinta dei bonifici del {{ $distinta->esecuzione_il->format('d/m/Y') }}</a>: registra lì il pagamento.</p>
                            @else
                                @foreach ($avvisi as $avviso)<div class="alert alert-warning py-2 small">{{ $avviso }}</div>@endforeach
                                @if ($fattura->ibanMaiUsato($noti))<p class="small text-muted">Nessun pagamento precedente sul conto {{ $fattura->contoDaPagare() }}: prima di usarlo controlla che sia del fornitore.</p>@endif
                                <form method="POST" action="{{ route('fatture-ricevute.paga', $fattura) }}" class="row g-2 align-items-end mb-3">
                                    @csrf
                                    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="data-{{ $fattura->id }}">Pagata il</label><input type="date" class="form-control form-control-sm" id="data-{{ $fattura->id }}" name="data" value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" required></div>
                                    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="metodo-{{ $fattura->id }}">Metodo</label><input type="text" class="form-control form-control-sm" id="metodo-{{ $fattura->id }}" name="metodo" maxlength="50" value="bonifico"></div>
                                    <div class="col-12 col-md-4"><label class="form-label small mb-1" for="cat-{{ $fattura->id }}">Categoria</label>
                                        <select class="form-select form-select-sm" id="cat-{{ $fattura->id }}" name="categoria_id">
                                            <option value="">Nessuna</option>
                                            @foreach ($categorie->where('tipo', $fattura->isNotaCredito() ? 'entrata' : 'uscita') as $categoria)<option value="{{ $categoria->id }}" @selected($fattura->categoria_id === $categoria->id)>{{ $categoria->nome }}</option>@endforeach
                                        </select></div>
                                    <div class="col-auto"><button type="submit" class="btn btn-sm btn-success">Registra pagamento</button></div>
                                    @if ($fattura->iban !== null && ! $fattura->isNotaCredito())
                                        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="conto-{{ $fattura->id }}" name="conto_confermato" value="1"><label class="form-check-label small" for="conto-{{ $fattura->id }}">Ho fatto il bonifico su {{ $fattura->iban }}. Senza la spunta, le prossime fatture con questo conto si segnalano ancora.</label></div></div>
                                    @endif
                                    @if ((float) $fattura->ritenuta > 0)<p class="small text-muted mb-0">In prima nota va il netto di {{ $euro($fattura->daPagare()) }}. La ritenuta di {{ $euro($fattura->ritenuta) }} si versa con l'F24 entro il 16 del mese dopo il pagamento, e si registra quando la versi: usa una categoria non commerciale, perché l'IVA della fattura è già contata tutta.</p>@endif
                                </form>
                                <form method="POST" action="{{ route('fatture-ricevute.update', $fattura) }}">
                                    @csrf
                                    @method('PUT')
                                    @include('fatture._form-ricevuta', ['f' => $fattura])
                                    <button type="submit" class="btn btn-sm btn-primary mt-2">Salva modifiche</button>
                                </form>
                                @can('delete', $fattura)
                                    <form method="POST" action="{{ route('fatture-ricevute.destroy', $fattura) }}" class="mt-2" data-conferma="Eliminare questa fattura?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button>
                                    </form>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @endcan
            @empty
                <tr><td colspan="7" class="text-center text-muted py-4">Nessuna fattura.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $fatture->links() }}

@can('create', \App\Models\FatturaRicevuta::class)
    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card"><form method="POST" action="{{ route('fatture-ricevute.importa') }}" enctype="multipart/form-data" class="card-body">
                @csrf
                <h2 class="h5">Dal file XML</h2>
                <label class="form-label" for="file">File .xml o .p7m, anche più di uno</label>
                <input type="file" class="form-control" id="file" name="file[]" accept=".xml,.p7m" multiple required>
                <p class="form-text">Si scaricano dal portale «Fatture e corrispettivi». Fino a {{ \App\Http\Controllers\Fatture\FatturaRicevutaController::fileAllaVolta() }} per volta.</p>
                <button type="submit" class="btn btn-primary">Importa</button>
            </form></div>
        </div>
        <div class="col-lg-8">
            <div class="card"><form method="POST" action="{{ route('fatture-ricevute.store') }}" class="card-body">
                @csrf
                <h2 class="h5">A mano</h2>
                @include('fatture._form-ricevuta', ['f' => null])
                <button type="submit" class="btn btn-primary mt-3">Registra</button>
            </form></div>
        </div>
    </div>
@endcan
@endsection
