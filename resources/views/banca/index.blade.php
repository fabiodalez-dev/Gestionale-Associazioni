@extends('layouts.app')

@section('title', 'Banca')

@php($euro = fn ($v) => ((float) $v > 0 ? '+' : '−').' € '.number_format(abs((float) $v), 2, ',', '.'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-bank me-2"></i>Banca</h1>
        <p class="text-muted mb-0">Importa l'estratto conto e collega ogni riga a quote, fatture, rimborsi e prima nota.</p>
    </div>
    @can('create', \App\Models\RigaBanca::class)
        <form method="POST" action="{{ route('banca.importa') }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2">
            @csrf
            <label class="visually-hidden" for="file">File dell'estratto conto</label>
            <input type="file" class="form-control w-auto mw-100" id="file" name="file" accept=".xml,.csv,.txt,.xlsx,.xls" required>
            <button type="submit" class="btn btn-primary">Importa</button>
        </form>
    @endcan
</div>
<p class="small text-muted">File accettati: XML CAMT.053, CSV ed Excel con una colonna della data e una dell'importo (o entrate e uscite). Una riga già importata non si ripete.</p>

<ul class="nav nav-tabs mb-3">
    @foreach (\App\Models\RigaBanca::STATI as $chiave => $nome)
        <li class="nav-item"><a class="nav-link {{ $stato === $chiave ? 'active' : '' }}" href="{{ route('banca.index', ['stato' => $chiave]) }}">{{ $nome }} <span class="badge text-bg-secondary">{{ $conteggi[$chiave] ?? 0 }}</span></a></li>
    @endforeach
</ul>

@if ($stato === \App\Models\RigaBanca::STATO_NUOVA && $righe->isNotEmpty())
    @can('create', \App\Models\RigaBanca::class)
        <form method="POST" action="{{ route('banca.abbina-sicure') }}" class="mb-3" data-conferma="Abbinare le righe con una sola proposta sicura? Quote, fatture e rimborsi risulteranno pagati.">
            @csrf
            <button type="submit" class="btn btn-outline-primary"><i class="bi bi-magic me-1"></i>Abbina le righe sicure</button>
        </form>
    @endcan
@endif

@forelse ($righe as $riga)
    <div class="card mb-2"><div class="card-body py-2">
        <div class="d-flex justify-content-between gap-3">
            <div class="text-break"><span class="text-muted small">{{ $riga->data->format('d/m/Y') }}</span><br>{{ $riga->descrizione }}</div>
            <div class="fw-semibold text-nowrap {{ (float) $riga->importo > 0 ? 'text-success' : 'text-danger' }}">{{ $euro($riga->importo) }}</div>
        </div>
        @if ($riga->movimento)
            <div class="small text-muted">Prima nota: {{ $riga->movimento->descrizione }}, {{ $riga->movimento->data->format('d/m/Y') }}</div>
        @elseif ($riga->pagamentoCumulativo)
            <div class="small text-muted">Pagamento unico {{ $riga->pagamentoCumulativo->codice }}</div>
        @elseif ($riga->distinta)
            <div class="small text-muted">Addebiti SEPA del {{ $riga->distinta->addebito_il->format('d/m/Y') }}</div>
        @endif
        @can('update', $riga)
            @if ($riga->stato === \App\Models\RigaBanca::STATO_NUOVA)
                @if (($proposte[$riga->id] ?? []) !== [])
                    <form method="POST" action="{{ route('banca.abbina', $riga) }}" class="row g-2 mt-1">
                        @csrf
                        <div class="col-12 col-md"><label class="visually-hidden" for="p-{{ $riga->id }}">Proposta</label>
                            <select class="form-select form-select-sm" id="p-{{ $riga->id }}" name="proposta">
                                @foreach ($proposte[$riga->id] as $proposta)<option value="{{ $proposta['valore'] }}">{{ $proposta['etichetta'] }}{{ $proposta['sicura'] ? ' (sicura)' : '' }}</option>@endforeach
                            </select></div>
                        <div class="col-auto"><button type="submit" class="btn btn-sm btn-success">Abbina</button></div>
                    </form>
                @endif
                <details class="mt-2">
                    <summary class="small">Registra come nuovo movimento o metti da parte</summary>
                    <form method="POST" action="{{ route('banca.movimento', $riga) }}" class="row g-2 mt-1">
                        @csrf
                        <div class="col-12 col-md-5"><label class="visually-hidden" for="d-{{ $riga->id }}">Descrizione</label><input type="text" class="form-control form-control-sm" id="d-{{ $riga->id }}" name="descrizione" maxlength="500" required value="{{ \Illuminate\Support\Str::limit($riga->descrizione, 490) }}"></div>
                        <div class="col-12 col-md-4"><label class="visually-hidden" for="c-{{ $riga->id }}">Categoria</label>
                            <select class="form-select form-select-sm" id="c-{{ $riga->id }}" name="categoria_id"><option value="">Senza categoria</option>@foreach ($categorie->where('tipo', (float) $riga->importo > 0 ? 'entrata' : 'uscita') as $categoria)<option value="{{ $categoria->id }}">{{ $categoria->nome }}</option>@endforeach</select></div>
                        <div class="col-auto"><button type="submit" class="btn btn-sm btn-primary">Registra</button></div>
                    </form>
                    <form method="POST" action="{{ route('banca.ignora', $riga) }}" class="mt-2">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Metti da parte</button></form>
                </details>
            @else
                <form method="POST" action="{{ route('banca.riapri', $riga) }}" class="mt-1" data-conferma="Rimettere la riga fra quelle da abbinare? I pagamenti già registrati restano.">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Riapri</button></form>
            @endif
        @endcan
    </div></div>
@empty
    <p class="text-center text-muted py-4">Nessuna riga.</p>
@endforelse
{{ $righe->links() }}
@endsection
