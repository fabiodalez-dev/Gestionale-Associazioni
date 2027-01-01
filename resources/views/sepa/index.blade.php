@extends('layouts.app')

@section('title', 'Addebiti SEPA')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))
@php($pronto = $associazione->sepa()->creditore !== '' && $associazione->fatturazione()->iban !== '')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-arrow-repeat me-2"></i>Addebiti SEPA</h1>
    <p class="text-muted mb-0">Quote addebitate sul conto dei soci che hanno firmato un mandato. Il file si carica sul sito della banca.</p>
</div>

@if (! $pronto)
    <div class="alert alert-info">Serve un contratto SDD con la banca: ti assegna l'identificativo del creditore da scrivere in fondo a questa pagina.</div>
@endif

@can('create', \App\Models\DistintaSepa::class)
    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">Nuova distinta</h2>
        <form method="GET" class="row g-2 align-items-end mb-3">
            <div class="col-auto"><label class="form-label" for="addebito_il">Data di addebito</label><input type="date" class="form-control" id="addebito_il" name="addebito_il" min="{{ $minimo->toDateString() }}" value="{{ $data->toDateString() }}"></div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra quote</button></div>
        </form>
        @if ($addebitabili->isEmpty())
            <p class="text-muted mb-0">Nessuna quota da addebitare: servono quote non pagate di soci con un mandato valido.</p>
        @else
            <form method="POST" action="{{ route('sepa.store') }}">
                @csrf
                <input type="hidden" name="addebito_il" value="{{ $data->toDateString() }}">
                <div class="table-responsive" style="max-height: 24rem">
                    <table class="table table-sm align-middle">
                        <thead><tr><th></th><th>Socio</th><th>Quota</th><th>Scadenza</th><th class="text-end">Importo</th></tr></thead>
                        <tbody>
                            @foreach ($addebitabili as $voce)
                                <tr>
                                    <td><input type="checkbox" class="form-check-input" name="quote[]" id="q-{{ $voce['quota']->id }}" value="{{ $voce['quota']->id }}" checked></td>
                                    <td><label for="q-{{ $voce['quota']->id }}">{{ $voce['quota']->socio->nome_completo }}</label></td>
                                    <td>{{ $voce['quota']->tipo }} {{ $voce['quota']->annoScritto() }}</td>
                                    <td>{{ $voce['quota']->data_scadenza->format('d/m/Y') }}</td>
                                    <td class="text-end text-nowrap">{{ $euro($voce['quota']->importo) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="form-check my-2"><input type="checkbox" class="form-check-input" id="avvisa" name="avvisa" value="1" checked><label class="form-check-label" for="avvisa">Avvisa i soci per email. Il preavviso è di 14 giorni, se il mandato non ne prevede uno più breve.</label></div>
                <button type="submit" class="btn btn-primary" @disabled(! $pronto)>Crea distinta</button>
            </form>
        @endif
    </div></div>
@endcan

<h2 class="h5">Distinte</h2>
<div class="table-responsive mb-4">
    <table class="table table-hover align-middle">
        <thead><tr><th>Addebito</th><th>Quote</th><th class="text-end">Totale</th><th>Stato</th></tr></thead>
        <tbody>
            @forelse ($distinte as $distinta)
                <tr><td><a href="{{ route('sepa.show', $distinta) }}">{{ $distinta->addebito_il->format('d/m/Y') }}</a></td><td>{{ $distinta->addebiti_count }}</td><td class="text-end text-nowrap">{{ $distinta->totaleScritto() }}</td>
                    <td><span class="badge text-bg-{{ $distinta->esito_il ? 'success' : 'warning' }}">{{ $distinta->esito_il ? 'Esito registrato' : 'In corso' }}</span></td></tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted py-3">Nessuna distinta.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<h2 class="h5">Mandati</h2>
<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead><tr><th>Socio</th><th>Conto</th><th>Riferimento</th><th>Firmato</th><th></th></tr></thead>
        <tbody>
            @forelse ($mandati as $mandato)
                <tr @class(['text-muted' => $mandato->revocato_il])>
                    <td>{{ $mandato->socio?->nome_completo }}<div class="small text-muted">{{ $mandato->intestatario }}</div></td>
                    <td class="text-nowrap">{{ $mandato->ibanMascherato() }}</td>
                    <td>{{ $mandato->riferimento }}</td>
                    <td>{{ $mandato->firmato_il->format('d/m/Y') }}</td>
                    <td class="text-end">
                        @if ($mandato->revocato_il)
                            Revocato il {{ $mandato->revocato_il->format('d/m/Y') }}
                        @else
                            @can('update', $mandato)
                                <form method="POST" action="{{ route('sepa.mandati.revoca', $mandato) }}" data-conferma="Revocare il mandato?">@csrf<button type="submit" class="btn btn-sm btn-outline-danger">Revoca</button></form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-3">Nessun mandato.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $mandati->links() }}

<div class="row g-4 mt-1">
    @can('create', \App\Models\MandatoSepa::class)
        <div class="col-lg-6"><div class="card"><form method="POST" action="{{ route('sepa.mandati.store') }}" class="card-body row g-2">
            @csrf
            <h2 class="h5">Registra un mandato firmato</h2>
            <div class="col-4"><label class="form-label" for="numero_socio">N. socio *</label><input type="text" class="form-control" id="numero_socio" name="numero_socio" maxlength="50" required value="{{ old('numero_socio') }}"></div>
            <div class="col-8"><label class="form-label" for="intestatario">Intestatario del conto *</label><input type="text" class="form-control" id="intestatario" name="intestatario" maxlength="70" required value="{{ old('intestatario') }}"></div>
            <div class="col-8"><label class="form-label" for="iban">IBAN *</label><input type="text" class="form-control" id="iban" name="iban" maxlength="42" required autocomplete="off"></div>
            <div class="col-4"><label class="form-label" for="firmato_il">Firmato il *</label><input type="date" class="form-control" id="firmato_il" name="firmato_il" required value="{{ old('firmato_il', \App\Support\OraItaliana::oggi()->toDateString()) }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Registra</button></div>
        </form></div></div>
    @endcan
    @can('manageSettings', $associazione)
        <div class="col-lg-6"><div class="card"><form method="POST" action="{{ route('sepa.impostazioni') }}" class="card-body row g-2">
            @csrf
            @method('PUT')
            <h2 class="h5">Dati dell'associazione</h2>
            <div class="col-12"><label class="form-label" for="creditore">Identificativo del creditore *</label><input type="text" class="form-control" id="creditore" name="creditore" maxlength="42" required value="{{ old('creditore', $associazione->sepa()->creditore) }}"></div>
            <div class="col-12"><label class="form-label" for="iban-ass">IBAN dell'associazione *</label><input type="text" class="form-control" id="iban-ass" name="iban" maxlength="42" required value="{{ $associazione->fatturazione()->iban }}"></div>
            <div class="col-12"><label class="form-label" for="versione">Formato del file</label>
                <select class="form-select" id="versione" name="versione">@foreach (\App\Settings\SepaSettings::VERSIONI as $codice => $nome)<option value="{{ $codice }}" @selected($associazione->sepa()->versione === $codice)>{{ $nome }}</option>@endforeach</select>
                <div class="form-text">Chiedi alla banca quale accetta. Alcune banche italiane vogliono il formato CBI, che è diverso.</div></div>
            <div class="col-12"><button type="submit" class="btn btn-outline-primary">Salva</button></div>
        </form></div></div>
    @endcan
</div>
@endsection
