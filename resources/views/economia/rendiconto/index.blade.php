@extends('layouts.app')

@section('title', 'Rendiconto per cassa')

@php
    use App\Support\VociRendiconto;

    /** @var \App\Services\Economia\RendicontoPerCassa $rendiconto */
    $anno = $rendiconto->anno;
    $cal = $rendiconto->calendario;
    $importo = fn (float $valore) => '€ '.number_format($valore, 2, ',', '.');
    $saldi = $rendiconto->disponibilita();
    $entrate = $rendiconto->entratePerLimiti();
    $differenza = $rendiconto->differenza();
    $puoGestire = auth()->user()?->can('gestisci', \App\Models\RendicontoCassa::class);
    $daAssegnare = $categorie->whereNull('voce_rendiconto')->count();
    $campo = fn (?float $valore) => $valore === null ? '' : number_format($valore, 2, '.', '');
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-file-earmark-spreadsheet me-2"></i>Rendiconto per cassa</h1>
        <p class="text-muted mb-0">Modelli D ed E degli enti del Terzo settore, calcolati dalla prima nota.</p>
    </div>
    <a href="{{ route('rendiconto-cassa.pdf', ['anno' => $anno, 'modello' => $modello]) }}" class="btn btn-primary"><i class="bi bi-file-earmark-pdf me-1"></i>Scarica PDF</a>
</div>

<form method="GET" action="{{ route('rendiconto-cassa.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="anno">Anno</label>
        <input type="number" class="form-control form-control-sm" id="anno" name="anno" min="2000" max="{{ \App\Support\OraItaliana::oggi()->year + 1 }}" value="{{ $anno }}" @if (! $cal->solare()) aria-describedby="annoAiuto" @endif>
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label small mb-1" for="modello">Modello</label>
        <select class="form-select form-select-sm" id="modello" name="modello">
            <option value="D" @selected($modello === 'D')>D — per voce</option>
            <option value="E" @selected($modello === 'E')>E — in forma aggregata</option>
        </select>
    </div>
    <div class="col-12 col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary w-100">Aggiorna</button></div>
    @if (! $cal->solare())<div class="col-12 form-text" id="annoAiuto">Esercizio {{ $cal->etichetta($anno) }}, {{ $cal->periodo($anno) }}. L'anno è quello in cui finisce.</div>@endif
</form>

@foreach ([$anno, $anno - 1] as $a)
    @if (($mancanti = $rendiconto->daClassificare($a))['numero'] > 0)
        <div class="alert alert-warning" data-da-classificare="{{ $a }}">
            <strong>{{ $mancanti['numero'] === 1 ? '1 movimento' : $mancanti['numero'].' movimenti' }} del {{ $cal->etichetta($a) }} fuori dal rendiconto</strong>
            perché senza una voce: entrate {{ $importo($mancanti['entrate']) }}, uscite {{ $importo($mancanti['uscite']) }}.
            Assegna una voce alle categorie qui sotto; i movimenti senza categoria si completano nella <a href="{{ route('prima-nota.index', array_combine(['dal', 'al'], $cal->giorni($a))) }}">prima nota</a>.
        </div>
    @endif
@endforeach

@if ($limiteSuperato === 'D')
    <div class="alert alert-warning" data-limite="D">Entrate del {{ $cal->etichetta($anno - 1) }}, quelle che contano per il {{ $cal->etichetta($anno) }}: {{ $importo($entrate) }}. Oltre {{ $personalita ? '60.000 € con la personalità giuridica' : '300.000 €' }} il rendiconto per cassa non basta: serve il bilancio con rendiconto gestionale.</div>
@elseif ($limiteSuperato === 'E')
    <div class="alert alert-warning" data-limite="E">Entrate del {{ $cal->etichetta($anno - 1) }}, quelle che contano per il {{ $cal->etichetta($anno) }}: {{ $importo($entrate) }}. Il Modello E è ammesso fino a 60.000 €: usa il Modello D. Con la personalità giuridica serve invece il bilancio con rendiconto gestionale.</div>
@endif
@if ($modello === 'E' && $anno < 2026)
    <div class="alert alert-warning" data-modello-e-anno>Il Modello E si usa dal rendiconto dell'esercizio 2026: per il {{ $anno }} usa il Modello D.</div>
@endif
@if ($differenza !== null && $differenza != 0)
    <div class="alert alert-warning" data-differenza>
        I conti non tornano di <strong>{{ $importo($differenza) }}</strong>: è la differenza tra la variazione di cassa e banca nell'anno e l'avanzo complessivo.
        Di solito mancano movimenti in prima nota o una voce, oppure un saldo è sbagliato.
    </div>
@elseif ($differenza !== null)
    <div class="alert alert-success" data-quadra>La variazione di cassa e banca coincide con l'avanzo complessivo.</div>
@endif

<div class="card mb-4"><div class="card-body table-responsive rendiconto">
    @include('economia.rendiconto._prospetto', ['classe' => 'table table-sm align-middle'])
</div></div>

@include('economia.rendiconto._esercizio')

@if ($puoGestire)
<div class="card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Cassa, banca e annotazioni</h2></div>
    <form method="POST" action="{{ route('rendiconto-cassa.dati') }}" class="card-body">
        @csrf
        @method('PUT')
        <input type="hidden" name="anno" value="{{ $anno }}">
        <input type="hidden" name="modello" value="{{ $modello }}">
        <fieldset @disabled($esercizio)>
        <div class="row g-3">
            @foreach ([['_precedente', 1], ['', 0]] as [$suffisso, $i])
                <div class="col-6 col-md-3">
                    <label class="form-label" for="saldo_cassa{{ $suffisso }}">Cassa al {{ $cal->al($anno - $i)->format('d/m/Y') }}</label>
                    <input type="number" step="0.01" min="0" class="form-control" id="saldo_cassa{{ $suffisso }}" name="saldo_cassa{{ $suffisso }}" value="{{ old('saldo_cassa'.$suffisso, $campo($saldi['cassa'][$i])) }}">
                    @if ($daiConti[$i]['cassa'] !== null)<div class="form-text" data-dai-conti>Dai conti: {{ $importo($daiConti[$i]['cassa']) }}@if ($contiFuori[$i]['cassa'] !== []) (senza {{ implode(', ', $contiFuori[$i]['cassa']) }}: il saldo iniziale è di dopo)@endif</div>@endif
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="saldo_banca{{ $suffisso }}">Banca al {{ $cal->al($anno - $i)->format('d/m/Y') }}</label>
                    <input type="number" step="0.01" class="form-control" id="saldo_banca{{ $suffisso }}" name="saldo_banca{{ $suffisso }}" value="{{ old('saldo_banca'.$suffisso, $campo($saldi['banca'][$i])) }}">
                    @if ($daiConti[$i]['banca'] !== null)<div class="form-text" data-dai-conti>Dai conti: {{ $importo($daiConti[$i]['banca']) }}@if ($contiFuori[$i]['banca'] !== []) (senza {{ implode(', ', $contiFuori[$i]['banca']) }}: il saldo iniziale è di dopo)@endif</div>@endif
                </div>
            @endforeach
            <div class="col-12">
                <label class="form-label" for="annotazioni">Annotazioni</label>
                <textarea class="form-control" id="annotazioni" name="annotazioni" rows="4" maxlength="5000">{{ old('annotazioni', $rendiconto->annotazioni()) }}</textarea>
                <div class="form-text">In fondo al PDF: carattere secondario e strumentale delle attività diverse (art. 13, comma 6), raccolte fondi occasionali (art. 48, comma 3), costi e proventi figurativi.</div>
                @if ($volontari['valore'] > 0 && ! $esercizio)
                    <div class="border rounded p-3 mt-2" data-costi-figurativi>
                        <p class="mb-2" id="costi-figurativi">Costi figurativi dei volontari iscritti nel registro: {{ rtrim(rtrim(number_format($volontari['ore'] - $volontari['senza_tariffa'], 2, ',', '.'), '0'), ',') }} ore effettivamente prestate, per un valore di {{ $importo($volontari['valore']) }}, calcolato con la retribuzione oraria lorda dei contratti collettivi (art. 3, comma 3, lettera a, DM 107/2021).</p>
                        @include('volontari-turni.valore._mancanti', ['mancanti' => $volontari['senza_tariffa'], 'dal' => $cal->giorni($anno)[0], 'al' => $cal->giorni($anno)[1]])
                        <button type="button" class="btn btn-outline-secondary" data-copia-da="costi-figurativi" data-copia-feedback="Copiato">Copia la frase</button>
                        <span class="form-text">Proposta da incollare nelle annotazioni. Prima controlla le <a href="{{ route('valore-ore.index', array_combine(['dal', 'al'], $cal->giorni($anno))) }}">tariffe e le ore</a>.</span>
                    </div>
                @endif
            </div>
        </div>
        </fieldset>
        @if ($esercizio)<p class="text-muted mt-3 mb-0">L'esercizio è chiuso: questi dati restano quelli approvati.</p>@else<button type="submit" class="btn btn-primary mt-3">Salva</button>@endif
    </form>
</div>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Voce di ogni categoria</h2></div>
    <form method="POST" action="{{ route('rendiconto-cassa.classifica') }}" class="card-body">
        @csrf
        @method('PUT')
        <input type="hidden" name="anno" value="{{ $anno }}">
        <input type="hidden" name="modello" value="{{ $modello }}">
        <p class="text-muted">
            La voce vale per tutti i movimenti della categoria, anche degli anni passati. Se una categoria mescola attività diverse, dividila in due.
            Gli incassi automatici (quote, prenotazioni, donazioni) restano però nella loro categoria: se vanno in sezioni diverse, correggi gli importi nel documento finale.
            In caso di dubbio chiedi al consulente.
            @if ($daAssegnare > 0)<strong>Senza voce: {{ $daAssegnare }}.</strong>@endif
        </p>
        <div class="row g-3">
            @foreach ($categorie as $categoria)
                @php
                    $proposta = $proposte[$categoria->id] ?? null;
                    $scelta = old('voci.'.$categoria->id, $categoria->voce_rendiconto ?? $proposta);
                @endphp
                <div class="col-md-6">
                    <label class="form-label mb-1" for="voce-{{ $categoria->id }}">
                        {{ $categoria->nome }} <span class="text-muted small">({{ $categoria->tipo }}, {{ $categoria->movimenti_count }} mov.)</span>
                        @if ($proposta)<span class="badge bg-info-subtle text-info-emphasis">proposta, da salvare</span>@endif
                    </label>
                    <select class="form-select form-select-sm" id="voce-{{ $categoria->id }}" name="voci[{{ $categoria->id }}]" @disabled(! $puoGestire)>
                        <option value="">Da classificare</option>
                        @foreach (VociRendiconto::opzioni($categoria->tipo) as $gruppo => $voci)
                            <optgroup label="{{ $gruppo }}">
                                @foreach ($voci as $codice => $voce)
                                    <option value="{{ $codice }}" @selected($scelta === $codice)>{{ $voce }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
            @endforeach
        </div>
        @if ($puoGestire)<button type="submit" class="btn btn-primary mt-3">Salva le voci</button>@endif
    </form>
    @can('creaCategoria', \App\Models\RendicontoCassa::class)
        <form method="POST" action="{{ route('rendiconto-cassa.categorie') }}" class="card-footer row g-2 align-items-end mx-0">
            @csrf
            <input type="hidden" name="anno" value="{{ $anno }}">
            <input type="hidden" name="modello" value="{{ $modello }}">
            <div class="col-12 col-md-5">
                <label class="form-label small mb-1" for="nuova-categoria">Nuova categoria</label>
                <input type="text" class="form-control form-control-sm" id="nuova-categoria" name="nome" maxlength="100" placeholder="es. Imposte, Giroconti, Raccolta di Natale" value="{{ old('nome') }}" required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small mb-1" for="nuova-categoria-tipo">Tipo</label>
                <select class="form-select form-select-sm" id="nuova-categoria-tipo" name="tipo">
                    @foreach (\App\Models\CategoriaMovimento::TIPI as $tipo)
                        <option value="{{ $tipo }}" @selected(old('tipo') === $tipo)>{{ ucfirst($tipo) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary w-100">Aggiungi</button></div>
        </form>
    @endcan
</div>

<p class="small text-muted">
    {{ $cal->solare() ? 'Anno solare' : 'Esercizio '.$cal->periodo($anno) }}, importi lordi della prima nota. I limiti si verificano sulle entrate dell'esercizio precedente.
    Modello D: enti non commerciali con entrate fino a 300.000 €, o fino a 60.000 € se hanno la personalità giuridica.
    Modello E: enti non commerciali con entrate fino a 60.000 €, dall'esercizio 2026. Prima del deposito al RUNTS fai verificare il rendiconto al consulente.
</p>
@endsection

@push('styles')
<style @cspNonce>
    .rendiconto .num { text-align: right; white-space: nowrap; }
    .rendiconto tr.sezione th { background: var(--bs-tertiary-bg); }
    .rendiconto tr.totale td, .rendiconto tr.avanzo td { font-weight: 600; }
</style>
@endpush
