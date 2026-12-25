@extends('layouts.app')

@section('title', 'Soglie di legge')

@php
    $etichette = [
        'ok' => ['Sotto la soglia', 'success', 'check-circle'],
        'vicina' => ['Vicina', 'warning', 'exclamation-triangle'],
        'superata' => ['Superata', 'danger', 'x-octagon'],
        'da_verificare' => ['Da verificare', 'warning', 'exclamation-triangle'],
        'dati_mancanti' => ['Mancano dati', 'secondary', 'question-circle'],
    ];
@endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-speedometer2 me-2"></i>Soglie di legge</h1>
    <p class="text-muted mb-0">Calcolate dai dati del gestionale. Norme lette il {{ \Illuminate\Support\Carbon::parse(\App\Support\SoglieDiLegge::VERIFICATE_IL)->format('d/m/Y') }}, quelle fiscali il {{ \Illuminate\Support\Carbon::parse(\App\Support\SoglieDiLegge::FISCALI_VERIFICATE_IL)->format('d/m/Y') }}: prima di decidere senti il tuo consulente.</p>
</div>

<div class="card mb-4">
    <div class="card-header">Tipo di ente</div>
    <div class="card-body">
        @if ($ente->tipo === '')<p class="mb-3">Indica che ente siete: da qui dipendono le soglie da seguire.</p>@endif
        @can('manageSettings', $associazione)
            <form method="POST" action="{{ route('soglie.ente') }}" class="row g-3 align-items-end">
                @csrf
                <div class="col-md-5"><label class="form-label" for="tipo">Iscrizione</label>
                    <select class="form-select" id="tipo" name="tipo" required><option value=""></option>@foreach (\App\Settings\EnteSettings::TIPI as $codice => $nome)<option value="{{ $codice }}" @selected(old('tipo', $ente->tipo) === $codice)>{{ $nome }}</option>@endforeach</select></div>
                <div class="col-md-4"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="personalita_giuridica" name="personalita_giuridica" value="1" @checked($ente->personalita_giuridica)><label class="form-check-label" for="personalita_giuridica">Ha la personalità giuridica</label></div></div>
                <div class="col-md-5"><label class="form-label" for="regime_fiscale">Regime fiscale</label>
                    <select class="form-select @error('regime_fiscale') is-invalid @enderror" id="regime_fiscale" name="regime_fiscale" aria-describedby="aiuto_regime"><option value="">Non indicato</option>@foreach (\App\Settings\EnteSettings::REGIMI as $codice => $nome)<option value="{{ $codice }}" @selected(old('regime_fiscale', $ente->regime_fiscale) === $codice)>{{ $nome }}</option>@endforeach</select>
                    @error('regime_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="aiuto_regime">Chiedilo al consulente: qui serve solo a scegliere i controlli.</div></div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary">Salva</button></div>
            </form>
        @else
            <p class="mb-0">{{ \App\Settings\EnteSettings::TIPI[$ente->tipo] ?? 'Non indicato' }}. Regime fiscale: {{ lcfirst(\App\Settings\EnteSettings::REGIMI[$ente->regime_fiscale] ?? 'non indicato') }}.</p>
        @endcan
    </div>
</div>

<form method="GET" action="{{ route('soglie.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="anno">Anno</label><input type="number" class="form-control form-control-sm" id="anno" name="anno" min="2000" max="{{ $calendario->corrente() }}" value="{{ $anno }}"></div>
    <div class="col-6 col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary">Aggiorna</button></div>
    @if (! $calendario->solare())<div class="col-12 form-text">Esercizio {{ $calendario->etichetta($anno) }}, {{ $calendario->periodo($anno) }}. L'anno è quello in cui finisce.</div>@endif
</form>

<div class="card mb-4"><ul class="list-group list-group-flush">
    @foreach ($voci as $voce)
        @php [$etichetta, $colore, $icona] = $etichette[$voce['stato']]; @endphp
        <li class="list-group-item" data-soglia="{{ $voce['codice'] }}" data-stato="{{ $voce['stato'] }}">
            <div class="d-flex justify-content-between flex-wrap gap-2">
                <strong>{{ $voce['nome'] }}</strong>
                <span class="badge text-bg-{{ $colore }}"><i class="bi bi-{{ $icona }} me-1"></i>{{ $etichetta }}</span>
            </div>
            <div>{{ $voce['dato'] }}</div>
            <div class="small text-muted">{{ $voce['testo'] }} <a href="{{ $voce['url'] }}" target="_blank" rel="noopener">{{ $voce['norma'] }}</a></div>
        </li>
    @endforeach
</ul></div>

@if ($categorie->isNotEmpty())
    <div class="card mb-4" id="nature">
        <div class="card-header">Natura delle entrate</div>
        <div class="card-body">
            <p>I controlli fiscali dividono le entrate secondo la natura della loro categoria. Per ognuna decidi con il consulente se è istituzionale o commerciale. Se una categoria ha entrate dei due tipi, creane un'altra dal <a href="{{ route('rendiconto-cassa.index') }}">rendiconto per cassa</a> e sposta i movimenti.</p>
            <p>Le fatture contano senza IVA. Gli altri incassi contano per l'importo registrato, a meno che il movimento indichi l'IVA.</p>
            @if ($proprie !== [])
                <div class="alert alert-warning" data-natura-propria>
                    <p class="mb-1">Questi incassi del {{ $calendario->etichetta($anno) }} non seguono la categoria:</p>
                    <ul class="mb-1">
                        @foreach ($categorie as $categoria)
                            @foreach ($proprie[$categoria->id] ?? [] as $natura => $importo)
                                <li>{{ $categoria->nome }}: {{ number_format($importo, 2, ',', '.') }} € contano come entrata {{ lcfirst(\App\Settings\AsdFiscoSettings::NATURE[$natura] ?? $natura) }}</li>
                            @endforeach
                        @endforeach
                    </ul>
                    <p class="mb-0">Vale la natura scritta sul corso, sul piano, sulla quota o sul movimento.@if ($associazione->asd()->attiva) Con la modalità sportiva una quota senza natura è istituzionale, come sulla sua ricevuta.@endif Nei movimenti scritti a mano la natura si cambia in prima nota. Per le quote si sceglie nel corso o nel piano e vale da quelle create dopo: le quote già create tengono la loro.</p>
                </div>
            @endif
            @if (auth()->user()?->can('gestisci', \App\Models\RendicontoCassa::class) && auth()->user()?->can('manageSettings', $associazione))
                <form method="POST" action="{{ route('soglie.nature') }}">
                    @csrf @method('PUT')
                    <div class="row g-3">
                        @foreach ($categorie as $categoria)
                            <div class="col-sm-6 col-lg-4">
                                <label class="form-label text-break" for="natura_{{ $categoria->id }}">{{ $categoria->nome }}</label>
                                <select class="form-select" id="natura_{{ $categoria->id }}" name="nature[{{ $categoria->id }}]">
                                    <option value="">Da scegliere</option>
                                    @foreach (\App\Settings\AsdFiscoSettings::NATURE as $valore => $nome)<option value="{{ $valore }}" @selected(old('nature.'.$categoria->id, $categoria->naturaAssegnata() ? $categoria->natura : '') === $valore)>{{ $nome }}</option>@endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary mt-3">Salva la natura</button>
                </form>
            @else
                <ul class="mb-0">@foreach ($categorie as $categoria)<li>{{ $categoria->nome }}: {{ $categoria->naturaAssegnata() ? lcfirst(\App\Settings\AsdFiscoSettings::NATURE[$categoria->natura]) : 'da scegliere' }}</li>@endforeach</ul>
            @endif
        </div>
    </div>
@endif

@if ($ente->terzoSettore())
    @can('gestisci', \App\Models\RendicontoCassa::class)
    <div class="card mb-4">
        <div class="card-header">Dati che il gestionale non calcola</div>
        <form method="POST" action="{{ route('soglie.dati') }}" class="card-body">
            @csrf @method('PUT')
            <input type="hidden" name="anno" value="{{ $anno }}">
            @foreach (['attuale' => $anno, 'precedente' => $anno - 1] as $quale => $a)
                <div class="row g-3 mb-3">
                    <div class="col-md-4"><label class="form-label" for="attivo_{{ $quale }}">Totale dell'attivo {{ $calendario->etichetta($a) }}</label><input type="number" step="0.01" min="0" class="form-control" id="attivo_{{ $quale }}" name="esercizi[{{ $quale }}][totale_attivo]" value="{{ old("esercizi.$quale.totale_attivo", $dati->get($a)?->totale_attivo) }}"></div>
                    <div class="col-md-4"><label class="form-label" for="dipendenti_{{ $quale }}">Dipendenti medi {{ $calendario->etichetta($a) }}</label><input type="number" step="0.01" min="0" class="form-control" id="dipendenti_{{ $quale }}" name="esercizi[{{ $quale }}][dipendenti_medi]" value="{{ old("esercizi.$quale.dipendenti_medi", $dati->get($a)?->dipendenti_medi) }}"></div>
                </div>
            @endforeach
            <button type="submit" class="btn btn-primary">Salva dati</button>
        </form>
    </div>
    @endcan
@endif
@endsection
