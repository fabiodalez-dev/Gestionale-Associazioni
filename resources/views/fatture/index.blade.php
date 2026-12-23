@extends('layouts.app')

@section('title', 'Fatture')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3">
    <div>
        <h1 class="h2"><i class="bi bi-receipt me-2"></i>Fatture</h1>
        <p class="text-muted mb-0">Il file XML si scarica da qui e si carica sul portale «Fatture e corrispettivi» dell'Agenzia delle entrate.</p>
    </div>
    @can('create', \App\Models\FatturaEmessa::class)
        <a href="{{ route('fatture.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuova fattura</a>
    @endcan
</div>

@include('fatture._schede')

@if (blank($associazione->partita_iva))
    <div class="alert alert-warning">Per emettere fatture serve la partita IVA dell'associazione, nelle configurazioni.</div>
@endif

<form method="GET" class="row g-2 mb-3">
    <div class="col-auto"><label class="visually-hidden" for="anno">Anno</label><input type="number" class="form-control" id="anno" name="anno" min="2000" max="2100" value="{{ $anno }}"></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra anno</button></div>
</form>

<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead><tr><th>Numero</th><th>Data</th><th>Cliente</th><th class="text-end">Totale</th><th>Stato</th></tr></thead>
        <tbody>
            @forelse ($fatture as $fattura)
                <tr>
                    <td><a href="{{ route('fatture.show', $fattura) }}">{{ $fattura->numeroCompleto() }}</a>@if ($fattura->tipo === \App\Models\FatturaEmessa::TIPO_NOTA_CREDITO) <span class="badge text-bg-light border">nota di credito</span>@endif</td>
                    <td>{{ $fattura->data->format('d/m/Y') }}</td>
                    <td>{{ $fattura->cliente['nome'] ?? $fattura->contattoEsterno?->nome }}</td>
                    <td class="text-end text-nowrap">{{ $euro($fattura->totale) }}</td>
                    <td>
                        @if ($fattura->isBozza())
                            <span class="badge text-bg-secondary">Bozza</span>
                        @elseif ($fattura->incassata_il)
                            <span class="badge text-bg-success">Saldata il {{ $fattura->incassata_il->format('d/m/Y') }}</span>
                        @elseif (! $fattura->isDaSaldare())
                            <span class="badge text-bg-secondary">{{ $fattura->compensata ? 'Scalata dalla fattura' : 'Stornata' }}</span>
                        @else
                            <span class="badge text-bg-warning">Da saldare</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Nessuna fattura nel {{ $anno }}.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $fatture->links() }}

@can('manageSettings', $associazione)
    <div class="card mt-4">
        <div class="card-header"><h2 class="h5 mb-0">Dati per le fatture</h2></div>
        <form method="POST" action="{{ route('fatture.impostazioni') }}" class="card-body row g-3">
            @csrf
            @method('PUT')
            <div class="col-md-5">
                <label class="form-label" for="regime_fiscale">Regime fiscale</label>
                <select class="form-select" id="regime_fiscale" name="regime_fiscale">
                    @foreach (\App\Settings\FatturazioneSettings::REGIMI as $codice => $nome)
                        <option value="{{ $codice }}" @selected(old('regime_fiscale', $associazione->fatturazione()->regime_fiscale) === $codice)>{{ $nome }}</option>
                    @endforeach
                </select>
                <div class="form-text">Con la legge 398/1991 chiedi al consulente quale codice indicare.</div>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="iban">IBAN dell'associazione</label>
                <input type="text" class="form-control" id="iban" name="iban" maxlength="42" value="{{ old('iban', $associazione->fatturazione()->iban) }}">
            </div>
            <fieldset class="col-12"><legend class="h6 mb-1">Hai già emesso fatture con un altro programma?</legend>
                <p class="form-text mt-0">Indica le ultime usate: numeri e nomi dei file continuano da lì, perché il Sistema di interscambio scarta i doppioni.</p>
                <div class="row g-2">
                    @foreach (['ultimo_numero' => 'Ultimo numero', 'ultimo_numero_anno' => 'Anno'] as $campo => $etichetta)
                        <div class="col-6 col-md-3"><label class="form-label small mb-1" for="{{ $campo }}">{{ $etichetta }}</label><input type="number" min="0" class="form-control" id="{{ $campo }}" name="{{ $campo }}" value="{{ old($campo, $associazione->fatturazione()->{$campo} ?: '') }}"></div>
                    @endforeach
                    @php($ultimoFile = $associazione->fatturazione()->ultimo_progressivo)
                    <div class="col-12 col-md-6"><label class="form-label small mb-1" for="ultimo_progressivo">Ultimo progressivo di file</label><input type="text" class="form-control" id="ultimo_progressivo" name="ultimo_progressivo" maxlength="5" pattern="[0-9A-Za-z]{1,5}" autocomplete="off" aria-describedby="aiuto-progressivo" value="{{ old('ultimo_progressivo', $ultimoFile > 0 ? \App\Services\Fatture\FatturaXml::progressivo($ultimoFile) : '') }}"><div class="form-text" id="aiuto-progressivo">La parte dopo il trattino basso: per <code>…_00040.xml</code> scrivi 00040.</div></div>
                </div>
            </fieldset>
            <div class="col-md-2 align-self-end"><button type="submit" class="btn btn-outline-primary w-100">Salva</button></div>
        </form>
    </div>
@endcan
@endsection
