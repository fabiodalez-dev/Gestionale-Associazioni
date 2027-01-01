@extends('layouts.app')

@section('title', 'Donazioni')

@php
    $badgeStato = [
        \App\Models\Donazione::STATO_PAGATA => 'success',
        \App\Models\Donazione::STATO_IN_ATTESA => 'warning',
        \App\Models\Donazione::STATO_ANNULLATA => 'secondary',
    ];
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-heart me-2"></i>Donazioni</h1>
    @can('create', \App\Models\Donazione::class)<a href="{{ route('donazioni.riepilogo') }}" class="btn btn-outline-primary">Riepiloghi annuali e 730</a>@endcan
</div>

@can('create', \App\Models\Donazione::class)
    <details class="card mb-3" @if ($errors->any()) open @endif>
        <summary class="card-body py-3">Registra una donazione ricevuta fuori dal sito</summary>
        <form method="POST" action="{{ route('donazioni.store') }}" class="card-body row g-2 pt-0">
            @csrf
            <div class="col-md-4"><label class="form-label" for="donatore_nome">Donatore *</label><input type="text" class="form-control" id="donatore_nome" name="donatore_nome" maxlength="150" required value="{{ old('donatore_nome') }}"></div>
            <div class="col-md-4"><label class="form-label" for="donatore_codice_fiscale">Codice fiscale</label><input type="text" class="form-control text-uppercase" id="donatore_codice_fiscale" name="donatore_codice_fiscale" maxlength="16" value="{{ old('donatore_codice_fiscale') }}"></div>
            <div class="col-md-4"><label class="form-label" for="donatore_email">Email</label><input type="email" class="form-control" id="donatore_email" name="donatore_email" maxlength="255" value="{{ old('donatore_email') }}"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="importo">Importo *</label><input type="number" step="0.01" min="0.01" class="form-control" id="importo" name="importo" required value="{{ old('importo') }}"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="pagata_at">Data *</label><input type="date" class="form-control" id="pagata_at" name="pagata_at" required value="{{ old('pagata_at', \App\Support\OraItaliana::oggi()->toDateString()) }}"></div>
            <div class="col-md-4"><label class="form-label" for="gateway">Metodo *</label><select class="form-select" id="gateway" name="gateway">@foreach (\App\Http\Controllers\Economia\DonazioneAdminController::METODI as $codice => $nome)<option value="{{ $codice }}" @selected(old('gateway') === $codice)>{{ $nome }}</option>@endforeach</select></div>
            @if ($raccolte->isNotEmpty())
                <div class="col-md-4"><label class="form-label" for="raccolta_id">Raccolta fondi</label><select class="form-select" id="raccolta_id" name="raccolta_id"><option value="">Nessuna</option>@foreach ($raccolte as $r)<option value="{{ $r->id }}" @selected(old('raccolta_id') === $r->id)>{{ $r->nome }}</option>@endforeach</select></div>
            @endif
            <div class="col-12">
                <div class="form-check"><input type="checkbox" class="form-check-input" id="no_precompilata" name="no_precompilata" value="1" @checked(old('no_precompilata'))><label class="form-check-label" for="no_precompilata">Il donatore non vuole la comunicazione per il 730 precompilato</label></div>
                <div class="form-check"><input type="checkbox" class="form-check-input" id="anonimo" name="anonimo" value="1" @checked(old('anonimo'))><label class="form-check-label" for="anonimo">Non mostrare il nome in pubblico</label></div>
                <div class="form-check"><input type="checkbox" class="form-check-input" id="ricevuta" name="ricevuta" value="1"><label class="form-check-label" for="ricevuta">Manda il ringraziamento per email</label></div>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Registra</button></div>
        </form>
    </details>
@endcan

@if ($ricorrenti->isNotEmpty())
    <h2 class="h5">Donazioni ricorrenti attive</h2>
    <div class="table-responsive mb-3"><table class="table align-middle">
        <thead><tr><th>Donatore</th><th>Frequenza</th><th>Ricevute</th><th class="text-end">Importo</th><th></th></tr></thead>
        <tbody>@foreach ($ricorrenti as $ricorrenza)
            <tr><td>{{ $ricorrenza->donatore_nome ?: ($recapiti ? $ricorrenza->donatore_email : 'Senza nome') }}</td><td>{{ \App\Models\DonazioneRicorrente::FREQUENZE[$ricorrenza->frequenza] ?? '' }}</td><td>{{ $ricorrenza->donazioni_count }}</td><td class="text-end text-nowrap">&euro; {{ number_format((float) $ricorrenza->importo, 2, ',', '.') }}</td>
                <td class="text-end">@can('update', $ricorrenza)<form method="POST" action="{{ route('donazioni.ricorrenti.ferma', $ricorrenza) }}" data-conferma="Fermare gli addebiti futuri?">@csrf<button type="submit" class="btn btn-sm btn-outline-danger">Ferma</button></form>@endcan</td></tr>
        @endforeach</tbody>
    </table></div>
@endif

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-4">
        <div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small">Totale incassato</div>
            <div class="fs-5 fw-semibold text-success">&euro; {{ number_format($totalePagate, 2, ',', '.') }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-4">
        <div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small">Donazioni pagate</div>
            <div class="fs-5 fw-semibold">{{ $numeroPagate }}</div>
        </div></div>
    </div>
</div>

<form method="GET" action="{{ route('donazioni.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label for="filtroStato" class="form-label mb-0 small text-muted">Stato</label>
        <select name="stato" id="filtroStato" class="form-select" data-invio-automatico>
            <option value="">Tutte</option>
            @foreach (\App\Models\Donazione::STATI as $stato)
                <option value="{{ $stato }}" @selected($filtroStato === $stato)>{{ ucfirst(str_replace('_', ' ', $stato)) }}</option>
            @endforeach
        </select>
    </div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>Data</th>
                <th>Donatore</th>
                @if ($recapiti)<th>Email</th>@endif
                <th class="text-end">Importo</th>
                <th>Stato</th>
                <th>Gateway</th>
                <th>Transazione</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($donazioni as $donazione)
                <tr>
                    <td>{{ \App\Support\OraItaliana::di($donazione->pagata_at ?? $donazione->created_at)?->format($donazione->pagata_at?->isStartOfDay() ? 'd/m/Y' : 'd/m/Y H:i') }}</td>
                    <td>
                        {{ $donazione->anonimo ? 'Anonimo' : ($donazione->donatore_nome ?: '—') }}
                        @if ($donazione->anonimo && filled($donazione->donatore_nome))
                            <span class="badge bg-secondary ms-1" title="Il nome non è mostrato pubblicamente">anonima</span>
                        @endif
                    </td>
                    @if ($recapiti)<td>{{ $donazione->donatore_email ?: '—' }}</td>@endif
                    <td class="text-end fw-semibold">&euro; {{ number_format((float) $donazione->importo, 2, ',', '.') }}</td>
                    <td><span class="badge bg-{{ $badgeStato[$donazione->stato] ?? 'secondary' }}">{{ ucfirst(str_replace('_', ' ', $donazione->stato)) }}</span></td>
                    <td>{{ $donazione->gateway ? ucfirst($donazione->gateway) : '—' }}</td>
                    <td class="text-muted small">{{ $donazione->transaction_id ?: '—' }}</td>
                    <td class="text-end">
                        @if ($donazione->isPagata() && ($donazione->ricevuta || (filled($donazione->donatore_nome) && ! $donazione->rimborsata_il)))
                            @can('update', $donazione)<a href="{{ route('donazioni.ricevuta', $donazione) }}" class="btn btn-sm btn-outline-primary mb-1"@if (! $donazione->ricevuta) data-conferma="Emettere la ricevuta? Prende il prossimo numero, nella stessa serie delle quote."@endif>{{ $donazione->ricevuta ? 'Ricevuta '.$donazione->ricevuta->numero_completo : 'Emetti la ricevuta' }}</a>@endcan
                        @endif
                        @if ($donazione->rimborsata_il)
                            <span class="small text-muted">Rimborsata il {{ $donazione->rimborsata_il->format('d/m/Y') }}</span>
                        @elseif ($donazione->isPagata())
                            @can('update', $donazione)
                                <form method="POST" action="{{ route('donazioni.rimborsa', $donazione) }}" class="d-flex gap-1 justify-content-end" data-conferma="Registrare il rimborso di questa donazione?">
                                    @csrf
                                    <input type="date" name="data" class="form-control form-control-sm" style="width: 9.5rem" value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" aria-label="Data del rimborso">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Rimborsata</button>
                                </form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ $recapiti ? 8 : 7 }}" class="text-center text-muted py-4">Nessuna donazione ricevuta.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{ $donazioni->links() }}
@endsection
