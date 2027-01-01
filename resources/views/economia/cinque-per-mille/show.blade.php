@extends('layouts.app')

@section('title', 'Cinque per mille '.$contributo->anno_finanziario)

@php
    use App\Models\ContributoCinquePerMille;

    /** @var ContributoCinquePerMille $contributo */
    /** @var \App\Services\Economia\RendicontoCinquePerMille $rendiconto */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $conAccantonamento = (float) $contributo->accantonamento > 0;
    $modelloA = $rendiconto->perMacrovoce();
    $modelloB = $rendiconto->perMacrovoce(true);
    [$dal, $al] = $contributo->periodo();
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-piggy-bank me-2"></i>Cinque per mille {{ $contributo->anno_finanziario }}</h1>
        <p class="text-muted mb-0">{{ $euro($contributo->importo) }}, spese ammesse dal {{ $dal->format('d/m/Y') }} al {{ $al->format('d/m/Y') }}.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('cinque-per-mille.index') }}" class="btn btn-outline-secondary">Tutti i contributi</a>
        <a href="{{ route('cinque-per-mille.pdf', $contributo) }}" class="btn btn-primary"><i class="bi bi-file-earmark-pdf me-1"></i>Scarica prospetto</a>
    </div>
</div>

@if ($avvisi !== [])
    <div class="alert alert-warning" data-avvisi>
        <strong>Prima di firmare il rendiconto</strong>
        <ul class="mb-0">@foreach ($avvisi as $avviso)<li>{{ $avviso }}</li>@endforeach</ul>
    </div>
@else
    <div class="alert alert-success" data-completo>Il contributo è giustificato per intero.</div>
@endif
@if ($rendiconto->residuoAccantonamento() > 0)
    <p data-residuo-accantonamento>Accantonamento ancora da spendere: <strong>{{ $euro($rendiconto->residuoAccantonamento()) }}</strong>, entro il {{ $contributo->periodo(true)[1]->format('d/m/Y') }}.</p>
@endif

<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card h-100"><div class="card-body table-responsive">
            <h2 class="h5">Totali per macrovoce</h2>
            <table class="table table-sm mb-0">
                <thead><tr><th>Macrovoce</th><th class="text-end">Modello A</th>@if ($conAccantonamento)<th class="text-end">Modello B</th>@endif</tr></thead>
                <tbody>
                    @foreach (ContributoCinquePerMille::MACROVOCI as $codice => $voce)
                        <tr><td>{{ $codice }}. {{ $voce }}</td><td class="text-end text-nowrap">{{ $euro($modelloA[$codice]) }}</td>@if ($conAccantonamento)<td class="text-end text-nowrap">{{ $euro($modelloB[$codice]) }}</td>@endif</tr>
                    @endforeach
                    <tr><td>5. Accantonamento</td><td class="text-end text-nowrap">{{ $euro($contributo->accantonamento) }}</td>@if ($conAccantonamento)<td></td>@endif</tr>
                    <tr class="fw-bold"><td>Totale</td><td class="text-end text-nowrap" data-totale>{{ $euro($rendiconto->totale()) }}</td>@if ($conAccantonamento)<td class="text-end text-nowrap">{{ $euro(array_sum($modelloB)) }}</td>@endif</tr>
                </tbody>
            </table>
        </div></div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100"><div class="card-body">
            <h2 class="h5">Scadenze</h2>
            <ul class="list-unstyled mb-3">
                @foreach ($contributo->adempimenti() as $adempimento)
                    <li class="mb-2">
                        <i @class(['bi me-1', 'bi-check-circle-fill text-success' => $adempimento['fatto'], 'bi-circle' => ! $adempimento['fatto']])></i>
                        {{ $adempimento['titolo'] }}
                        <span @class(['small d-block ms-4', 'text-danger' => ! $adempimento['fatto'] && $adempimento['entro']->lt(\App\Support\OraItaliana::giorno()), 'text-muted' => $adempimento['fatto'] || $adempimento['entro']->gte(\App\Support\OraItaliana::giorno())])>
                            {{ $adempimento['fatto'] ? 'fatto il '.$adempimento['fatto']->format('d/m/Y') : 'entro il '.$adempimento['entro']->format('d/m/Y') }}
                        </span>
                    </li>
                @endforeach
            </ul>
            @unless ($contributo->vaTrasmesso())
                <p class="small text-muted mb-2">Sotto 20.000 € il rendiconto non si trasmette e non va pubblicato: si conserva in sede per 10 anni.</p>
            @endunless
            @if ($contributo->vaTrasmesso())
                <p class="small text-muted mb-0">Da 20.000 € in su il rendiconto si compila e si trasmette solo sulla <a href="https://servizi.lavoro.gov.it" target="_blank" rel="noopener noreferrer">piattaforma del Ministero</a>: usa il prospetto PDF per ricopiare i dati.</p>
            @else
                <p class="small text-muted mb-0">Il prospetto PDF contiene i dati da riportare sui <a href="https://www.lavoro.gov.it/temi-e-priorita/terzo-settore-e-responsabilita-sociale-imprese/focus-on/cinque-per-mille/pagine/la-rendicontazione-del-contributo" target="_blank" rel="noopener noreferrer">modelli del Ministero</a>: valgono solo quelli.</p>
            @endif
        </div></div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Spese imputate</h2></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Macrovoce</th><th>Pagata il</th><th>Descrizione</th><th class="text-end">Importo</th><th></th></tr></thead>
                <tbody>
                    @forelse ($rendiconto->spese as $spesa)
                        <tr>
                            <td>{{ $spesa->macrovoce }}@if ($spesa->da_accantonamento) <span class="badge bg-info-subtle text-info-emphasis">accantonamento</span>@endif</td>
                            <td>{{ $spesa->movimento?->data?->format('d/m/Y') }}</td>
                            <td>{{ $spesa->descrizione ?: $spesa->movimento?->descrizione }}</td>
                            <td class="text-end text-nowrap">{{ $euro($spesa->importo) }}</td>
                            <td class="text-end">
                                @can('update', $contributo)
                                    <form method="POST" action="{{ route('cinque-per-mille.spese.togli', [$contributo, $spesa]) }}" data-conferma="Togliere questa spesa dal rendiconto?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Togli la spesa"><i class="bi bi-x-lg"></i></button>
                                    </form>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">Nessuna spesa imputata.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @can('update', $contributo)
            <h3 class="h6 mt-3">Aggiungi una spesa dalla prima nota</h3>
            @if ($candidati === [])
                <p class="text-muted mb-0">Nessuna uscita da imputare nel periodo ammesso.</p>
            @else
                <form method="POST" action="{{ route('cinque-per-mille.spese.imputa', $contributo) }}" class="row g-2">
                    @csrf
                    <div class="col-12 col-lg-6">
                        <label class="form-label small mb-1" for="movimento_id">Movimento</label>
                        <select class="form-select form-select-sm" id="movimento_id" name="movimento_id" required>
                            @foreach ($candidati as $candidato)
                                <option value="{{ $candidato['movimento']->id }}" @selected(old('movimento_id') === $candidato['movimento']->id)>{{ $candidato['movimento']->data->format('d/m/Y') }}, {{ \Illuminate\Support\Str::limit((string) $candidato['movimento']->descrizione, 60) }} ({{ $euro($candidato['residuo']) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-lg-6">
                        <label class="form-label small mb-1" for="macrovoce">Macrovoce</label>
                        <select class="form-select form-select-sm" id="macrovoce" name="macrovoce" required>
                            @foreach (ContributoCinquePerMille::MACROVOCI as $codice => $voce)
                                <option value="{{ $codice }}" @selected(old('macrovoce') === (string) $codice)>{{ $codice }}. {{ $voce }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-lg-3">
                        <label class="form-label small mb-1" for="importo_spesa">Importo</label>
                        <input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="importo_spesa" name="importo_spesa" value="{{ old('importo_spesa') }}" placeholder="tutto il residuo">
                    </div>
                    <div class="col-12 col-lg-6">
                        <label class="form-label small mb-1" for="descrizione">Descrizione del giustificativo</label>
                        <input type="text" class="form-control form-control-sm" id="descrizione" name="descrizione" maxlength="255" placeholder="es. fattura 12 del 3 marzo, affitto sede">
                    </div>
                    @if ($conAccantonamento)
                        <div class="col-12">
                            <div class="form-check">
                                <input type="checkbox" class="form-check-input" id="da_accantonamento" name="da_accantonamento" value="1">
                                <label class="form-check-label" for="da_accantonamento">Pagata con la quota accantonata (Modello B)</label>
                            </div>
                        </div>
                    @endif
                    <div class="col-12"><button type="submit" class="btn btn-sm btn-primary">Imputa</button></div>
                </form>
                <p class="small text-muted mt-2 mb-0">
                    Non sono ammesse: pubblicità per il cinque per mille, investimenti finanziari, multe e sanzioni, spese rimborsate o già coperte da altri contributi.
                    Sul giustificativo va scritto: «Spesa sostenuta con il contributo cinque per mille, anno finanziario {{ $contributo->anno_finanziario }}».
                </p>
            @endif
        @endcan
    </div>
</div>

@can('update', $contributo)
    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Dati del contributo</h2></div>
        <form method="POST" action="{{ route('cinque-per-mille.update', $contributo) }}" class="card-body">
            @method('PUT')
            @include('economia.cinque-per-mille._form')
        </form>
    </div>
@endcan
@can('delete', $contributo)
    <form method="POST" action="{{ route('cinque-per-mille.destroy', $contributo) }}" data-conferma="Eliminare il contributo e le sue imputazioni? I movimenti di prima nota restano.">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-outline-danger">Elimina contributo</button>
    </form>
@endcan
@endsection
