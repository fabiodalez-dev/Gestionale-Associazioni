@extends('layouts.app')

@section('title', 'Bonifici in uscita')

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
    $oggi = \App\Support\OraItaliana::oggi();
    $scelte = old('voci');
    $conto = fn (?string $iban) => $iban === null ? '' : (auth()->user()?->can('create', \App\Models\DistintaBonifici::class) ? $iban : \App\Rules\Iban::mascherato($iban));
@endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-send me-2"></i>Bonifici in uscita</h1>
    <p class="text-muted mb-0">Rimborsi approvati e fatture dei fornitori da pagare con un file solo, da caricare sul sito della banca. Risultano pagati quando la banca li ha eseguiti.</p>
</div>

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Da pagare</h2>
    @if ($pagabili->isEmpty())
        <p class="text-muted mb-0">Niente da pagare con un bonifico: servono rimborsi approvati o fatture da pagare, con l'IBAN.</p>
    @else
        <form method="POST" action="{{ route('bonifici.store') }}">
            @csrf
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead><tr><th><span class="visually-hidden">Scegli</span></th><th>Beneficiario</th><th>Conto</th><th>Scadenza</th><th class="text-end">Importo</th></tr></thead>
                    <tbody>
                        @foreach ($pagabili as $voce)
                            <tr>
                                <td><input type="checkbox" class="form-check-input" name="voci[]" id="v-{{ $loop->index }}" value="{{ $voce['valore'] }}" @checked($scelte === null ? $voce['avvisi'] === [] && ! $voce['nuovo'] : in_array($voce['valore'], (array) $scelte, true))></td>
                                <td><label for="v-{{ $loop->index }}">{{ $voce['beneficiario'] }}</label><div class="small text-muted">{{ $voce['causale'] }}</div>
                                    @foreach ($voce['avvisi'] as $avviso)<div class="small text-danger"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>{{ $avviso }}</div>@endforeach
                                    @if ($voce['nuovo'])<div class="small text-muted">Primo pagamento su questo conto: controlla che sia di chi deve ricevere i soldi, poi sceglilo.</div>@endif
                                </td>
                                <td class="small text-break">{{ $conto($voce['iban']) }}</td>
                                <td @class(['text-nowrap', 'text-danger' => $voce['scadenza']?->lt($oggi)])>{{ $voce['scadenza']?->format('d/m/Y') }}</td>
                                <td class="text-end text-nowrap">{{ $euro($voce['importo']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @can('create', \App\Models\DistintaBonifici::class)
                @if ($conti->isEmpty())
                    <p class="alert alert-info mb-0">Per creare la distinta scrivi l'IBAN del conto dell'associazione in <a href="{{ route('conti.index') }}">Conti e casse</a>.</p>
                @else
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-6 col-lg-4"><label class="form-label" for="conto_id">Dal conto</label><select class="form-select" id="conto_id" name="conto_id" required>@foreach ($conti as $c)<option value="{{ $c->id }}" @selected(old('conto_id') === $c->id)>{{ $c->nome }}</option>@endforeach</select></div>
                        <div class="col-sm-6 col-lg-3"><label class="form-label" for="esecuzione_il">Data dei bonifici</label><input type="date" class="form-control" id="esecuzione_il" name="esecuzione_il" required min="{{ $oggi->toDateString() }}" value="{{ old('esecuzione_il', $oggi->addWeekday()->toDateString()) }}"></div>
                        <div class="col-auto"><button type="submit" class="btn btn-primary">Crea distinta</button></div>
                    </div>
                @endif
            @endcan
        </form>
    @endif
    @if ($altri->isNotEmpty())
        <details class="mt-3"><summary>Non si possono pagare da qui: {{ $altri->count() }}</summary>
            <ul class="small mb-0 mt-2">@foreach ($altri as $voce)<li>{{ $voce['beneficiario'] }}, {{ $voce['causale'] }}, {{ $euro($voce['importo']) }}: {{ $voce['motivo'] }}</li>@endforeach</ul>
        </details>
    @endif
</div></div>

<h2 class="h5">Distinte</h2>
<div class="table-responsive mb-4">
    <table class="table table-hover align-middle">
        <thead><tr><th>Data</th><th>Bonifici</th><th class="text-end">Totale</th><th>Stato</th></tr></thead>
        <tbody>
            @forelse ($distinte as $distinta)
                <tr><td><a href="{{ route('bonifici.show', $distinta) }}">{{ $distinta->esecuzione_il->format('d/m/Y') }}</a></td><td>{{ $distinta->bonifici->count() }}</td><td class="text-end text-nowrap">{{ $distinta->totaleScritto() }}</td>
                    <td><span class="badge text-bg-{{ $distinta->eseguita_il ? 'success' : 'warning' }}">{{ $distinta->eseguita_il ? 'Chiusa il '.$distinta->eseguita_il->format('d/m/Y') : 'In corso' }}</span></td></tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted py-3">Nessuna distinta.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $distinte->links() }}

@can('manageSettings', $associazione)
    <form method="POST" action="{{ route('bonifici.impostazioni') }}" class="row g-2 align-items-end">
        @csrf
        @method('PUT')
        <div class="col-sm-8 col-lg-5"><label class="form-label" for="versione_bonifici">Formato del file</label>
            <select class="form-select" id="versione_bonifici" name="versione_bonifici">@foreach (\App\Settings\SepaSettings::VERSIONI_BONIFICI as $codice => $nome)<option value="{{ $codice }}" @selected($associazione->sepa()->versione_bonifici === $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Salva</button></div>
        <div class="form-text">Chiedi alla banca quale accetta. Alcune banche italiane vogliono il formato CBI, che è diverso e qui non c'è.</div>
    </form>
@endcan
@endsection
