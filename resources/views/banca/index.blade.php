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
            @if ($conti->isNotEmpty())
                <label class="visually-hidden" for="conto_id">Conto dell'estratto</label>
                <select class="form-select w-auto mw-100" id="conto_id" name="conto_id"><option value="">Riconosci dal file</option>@foreach ($conti as $conto)<option value="{{ $conto->id }}" @selected(old('conto_id', $conti->count() === 1 ? $conto->id : null) === $conto->id)>{{ $conto->nome }}</option>@endforeach</select>
            @endif
            <button type="submit" class="btn btn-primary">Importa</button>
        </form>
    @endcan
</div>
<p class="small text-muted">File accettati: XML CAMT.053, CSV ed Excel con una colonna della data e una dell'importo (o entrate e uscite). Una riga già importata non si ripete. Vale anche il CSV delle attività di PayPal: la commissione diventa una riga a parte e si saltano le operazioni non completate o non in euro.@if ($conti->isNotEmpty()) «Riconosci dal file» funziona con gli XML, se il conto ha il suo IBAN in Conti; con più conti, per CSV ed Excel va scelto. I trasferimenti fra i vostri conti si registrano in Conti come giroconto e qui si mettono da parte.@endif</p>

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
            <div class="text-break"><span class="text-muted small">{{ $riga->data->format('d/m/Y') }}@if ($riga->conto) · {{ $riga->conto->nome }}@endif</span><br>{{ $riga->descrizione }}</div>
            <div class="fw-semibold text-nowrap {{ (float) $riga->importo > 0 ? 'text-success' : 'text-danger' }}">{{ $euro($riga->importo) }}</div>
        </div>
        @if ($riga->movimento)
            <div class="small text-muted">Prima nota: {{ $riga->movimento->descrizione }}, {{ $riga->movimento->data->format('d/m/Y') }}</div>
        @elseif ($riga->pagamentoCumulativo)
            <div class="small text-muted">Pagamento unico {{ $riga->pagamentoCumulativo->codice }}</div>
        @elseif ($riga->distintaBonifici)
            <div class="small text-muted">Distinta di bonifici del {{ $riga->distintaBonifici->esecuzione_il->format('d/m/Y') }}</div>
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
                @isset($donatori[$riga->id])
                    @php($qui = old('riga_donazione') === $riga->id)
                    <details class="mt-2" @if ($qui) open @endif>
                        <summary class="small">Registra come donazione</summary>
                        <form method="POST" action="{{ route('banca.donazione', $riga) }}" class="row g-2 mt-1">
                            @csrf
                            <input type="hidden" name="riga_donazione" value="{{ $riga->id }}">
                            <p class="form-text col-12 mb-0">Se è già fra le donazioni, abbina invece il suo movimento. Controlla nome, codice fiscale ed email: chi ordina il bonifico può non essere il donatore, e i dati finiscono nel riepilogo annuale e nel 730 precompilato.</p>
                            <div class="col-12 col-md-4"><label class="form-label small" for="dn-{{ $riga->id }}">Donatore *</label><input type="text" class="form-control form-control-sm" id="dn-{{ $riga->id }}" name="donatore_nome" maxlength="150" required value="{{ $qui ? old('donatore_nome') : $donatori[$riga->id]['nome'] }}"></div>
                            <div class="col-12 col-md-4"><label class="form-label small" for="dc-{{ $riga->id }}">Codice fiscale</label><input type="text" class="form-control form-control-sm text-uppercase" id="dc-{{ $riga->id }}" name="donatore_codice_fiscale" maxlength="16" value="{{ $qui ? old('donatore_codice_fiscale') : $donatori[$riga->id]['codice_fiscale'] }}"></div>
                            <div class="col-12 col-md-4"><label class="form-label small" for="de-{{ $riga->id }}">Email</label><input type="email" class="form-control form-control-sm" id="de-{{ $riga->id }}" name="donatore_email" maxlength="255" value="{{ $qui ? old('donatore_email') : $donatori[$riga->id]['email'] }}"></div>
                            @if ($raccolte->isNotEmpty())
                                <div class="col-12 col-md-4"><label class="form-label small" for="dr-{{ $riga->id }}">Raccolta fondi</label><select class="form-select form-select-sm" id="dr-{{ $riga->id }}" name="raccolta_id"><option value="">Nessuna</option>@foreach ($raccolte as $r)<option value="{{ $r->id }}" @selected($qui && old('raccolta_id') === $r->id)>{{ $r->nome }}</option>@endforeach</select></div>
                            @endif
                            <div class="col-12">
                                @foreach (['no_precompilata' => 'Il donatore non vuole la comunicazione per il 730 precompilato', 'anonimo' => 'Non mostrare il nome in pubblico', 'ricevuta' => 'Manda il ringraziamento per email'] as $campo => $testo)
                                    <div class="form-check"><input type="checkbox" class="form-check-input" id="{{ $campo }}-{{ $riga->id }}" name="{{ $campo }}" value="1" @checked($qui && old($campo))><label class="form-check-label small" for="{{ $campo }}-{{ $riga->id }}">{{ $testo }}</label></div>
                                @endforeach
                            </div>
                            <div class="col-12"><button type="submit" class="btn btn-sm btn-primary">Registra la donazione</button></div>
                        </form>
                    </details>
                @endisset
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
