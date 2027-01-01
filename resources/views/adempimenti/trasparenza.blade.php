@extends('layouts.app')

@section('title', 'Contributi e compensi')

@php
    use App\Models\ElencoTrasparenza;
    $euro = fn (float $v) => number_format($v, 2, ',', '.').' €';
    $puoGestire = auth()->user()?->can('gestisci', ElencoTrasparenza::class);
@endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-journal-check me-2"></i>Contributi e compensi</h1>
    <p class="text-muted mb-0">Gli elenchi da pubblicare ogni anno nella pagina <a href="{{ route('pubblico.trasparenza', $associazione->slug) }}">Trasparenza</a> del sito. Vanno online solo quando li pubblichi.</p>
</div>

<form method="GET" action="{{ route('elenchi-trasparenza.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="anno">Anno</label><input type="number" class="form-control form-control-sm" id="anno" name="anno" min="2018" max="{{ \App\Support\OraItaliana::oggi()->year }}" value="{{ $anno }}"></div>
    <div class="col-6 col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary">Aggiorna</button></div>
</form>

@foreach (ElencoTrasparenza::TIPI as $tipo => $nome)
    @php
        $elenco = $elenchi->get($tipo);
        $voci = $elenco?->voci ?? collect();
        $contributi = $tipo === ElencoTrasparenza::CONTRIBUTI;
        $online = $elenco?->pubblicato_il !== null;
        $sulSito = $elenco?->sulSito() ?? false;
        // Dopo un errore si riempie solo il modulo da cui viene
        $aMano = old('tipo') === $tipo && ! old('movimento_id');
    @endphp
    <div class="card mb-4" data-elenco="{{ $tipo }}">
        <div class="card-header d-flex justify-content-between flex-wrap gap-2">
            <span>{{ $nome }} {{ $anno }}</span>
            @if ($sulSito && ! $associazione->frontend_pubblico_attivo)
                <span class="badge text-bg-warning">Il sito pubblico è spento</span>
            @else
                <span class="badge text-bg-{{ $online ? 'success' : 'secondary' }}">{{ $online ? ($sulSito ? 'Sul sito dal ' : 'Pubblicato altrove, segnato il ').$elenco->pubblicato_il->timezone('Europe/Rome')->format('d/m/Y') : 'Non pubblicato' }}</span>
            @endif
        </div>
        <div class="card-body">
            @if ($contributi)
                <p class="small text-muted">Contributi, sussidi e aiuti ricevuti da enti pubblici, nell'anno in cui sono stati incassati. Se il totale arriva a {{ $euro(ElencoTrasparenza::SOGLIA_CONTRIBUTI) }} vanno pubblicati tutti entro il 30 giugno dell'anno dopo, altrimenti si rischia una sanzione dell'1% (minimo 2.000 €). Non contano i pagamenti per servizi resi né il cinque per mille, che ha le sue regole.</p>
                @if (! $online && $totaleContributi >= ElencoTrasparenza::SOGLIA_CONTRIBUTI)<div class="alert alert-warning">Totale {{ $euro($totaleContributi) }}{{ $fuori->isNotEmpty() ? ', con quelli della prima nota ancora da aggiungere' : '' }}: l'elenco va pubblicato entro il {{ ElencoTrasparenza::termine($anno)->format('d/m/Y') }}.</div>@endif
                @if ($online && $fuori->isNotEmpty())<div class="alert alert-warning" data-da-aggiornare>In prima nota ci sono contributi che l'elenco pubblicato non ha: {{ $fuori->take(5)->map(fn ($m) => $m->data->format('d/m/Y').', '.$euro((float) $m->importo))->implode('; ') }}{{ $fuori->count() > 5 ? ' e altri '.($fuori->count() - 5) : '' }}. Toglilo dal sito, aggiungili e pubblicalo di nuovo.</div>@endif
            @else
                <p class="small text-muted">Compensi a qualsiasi titolo dati ad amministratori, organi di controllo, dirigenti e associati. Gli enti del Terzo settore con oltre {{ $euro($sogliaCompensi) }} di entrate li pubblicano ogni anno: nel {{ $anno }} le entrate sono {{ $euro($entrate) }}. Quando basta, scrivi la carica e non il nome: quello che scrivi qui diventa pubblico.</p>
            @endif

            @if ($voci->isEmpty())
                <p class="text-muted">Nessuna voce.</p>
            @else
                <div class="table-responsive"><table class="table align-middle">
                    <thead><tr><th>{{ $contributi ? 'Ente' : 'Carica o persona' }}</th><th>Causale</th>@if ($contributi)<th>Incassato il</th>@endif<th class="text-end">Importo</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($voci as $voce)
                        <tr>
                            <td>{{ $voce->soggetto }}@if ($voce->codice_fiscale)<div class="small text-muted">{{ $voce->codice_fiscale }}</div>@endif</td>
                            <td>{{ $voce->causale }}</td>
                            @if ($contributi)<td>{{ $voce->incassato_il?->format('d/m/Y') }}</td>@endif
                            <td class="text-end">{{ $euro((float) $voce->importo) }}@if ($voce->diversaDallaPrimaNota())<div class="small text-danger" data-voce-diversa>{{ $voce->movimento === null ? 'Eliminato dalla prima nota' : 'In prima nota: '.$euro((float) $voce->movimento->importo).' il '.$voce->movimento->data->format('d/m/Y') }}</div>@endif</td>
                            <td class="text-end">@if ($puoGestire && ! $online)<form method="POST" action="{{ route('elenchi-trasparenza.voci.destroy', $voce) }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Togli {{ $voce->soggetto }}"><i class="bi bi-x-lg"></i></button></form>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><th colspan="{{ $contributi ? 3 : 2 }}">Totale</th><th class="text-end">{{ $euro($elenco->totale()) }}</th><th></th></tr></tfoot>
                </table></div>
            @endif

            @if ($online && ! $sulSito)<p>Pubblicato su <a href="{{ $elenco->indirizzo_esterno }}" target="_blank" rel="noopener noreferrer">{{ $elenco->indirizzo_esterno }}</a>.</p>@endif
            @if ($puoGestire && $online)
                <form method="POST" action="{{ route('elenchi-trasparenza.ritira', $elenco) }}" data-conferma="{{ $sulSito ? 'Togliere l\'elenco dal sito?' : 'Segnare l\'elenco come non pubblicato?' }}">@csrf<button type="submit" class="btn btn-outline-secondary">{{ $sulSito ? 'Togli dal sito per modificarlo' : 'Riapri per modificarlo' }}</button></form>
            @elseif ($puoGestire)
                @if ($contributi && $fuori->isNotEmpty())
                    <h2 class="h6 mt-3">Dalla prima nota</h2>
                    @foreach ($fuori->take(100) as $movimento)
                        <form method="POST" action="{{ route('elenchi-trasparenza.voci.store') }}" class="row g-2 align-items-end mb-2">
                            @csrf
                            <input type="hidden" name="tipo" value="{{ $tipo }}"><input type="hidden" name="anno" value="{{ $anno }}">
                            <input type="hidden" name="movimento_id" value="{{ $movimento->id }}"><input type="hidden" name="importo" value="{{ $movimento->importo }}"><input type="hidden" name="incassato_il" value="{{ $movimento->data->toDateString() }}">
                            <div class="col-md-2 small">{{ $movimento->data->format('d/m/Y') }}<br>{{ $euro((float) $movimento->importo) }}</div>
                            <div class="col-md-4"><label class="form-label small mb-1" for="ente_{{ $movimento->id }}">Ente</label><input type="text" class="form-control form-control-sm" id="ente_{{ $movimento->id }}" name="soggetto" maxlength="200" required value="{{ old('movimento_id') === $movimento->id ? old('soggetto') : '' }}"></div>
                            <div class="col-md-4"><label class="form-label small mb-1" for="causale_{{ $movimento->id }}">Causale</label><input type="text" class="form-control form-control-sm" id="causale_{{ $movimento->id }}" name="causale" maxlength="500" required value="{{ old('movimento_id') === $movimento->id ? old('causale') : $movimento->descrizione }}"></div>
                            <div class="col-md-2"><button type="submit" class="btn btn-sm btn-outline-primary">Aggiungi</button></div>
                        </form>
                    @endforeach
                    @if ($fuori->count() > 100)<p class="small text-muted">E altri {{ $fuori->count() - 100 }}: compaiono dopo aver aggiunto questi.</p>@endif
                @endif
                <h2 class="h6 mt-3">Aggiungi a mano</h2>
                <form method="POST" action="{{ route('elenchi-trasparenza.voci.store') }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="tipo" value="{{ $tipo }}"><input type="hidden" name="anno" value="{{ $anno }}">
                    <div class="col-md-3"><label class="form-label small mb-1" for="soggetto_{{ $tipo }}">{{ $contributi ? 'Ente' : 'Carica o persona' }}</label><input type="text" class="form-control form-control-sm" id="soggetto_{{ $tipo }}" name="soggetto" maxlength="200" required value="{{ $aMano ? old('soggetto') : '' }}"></div>
                    <div class="col-md-3"><label class="form-label small mb-1" for="causale_{{ $tipo }}">Causale</label><input type="text" class="form-control form-control-sm" id="causale_{{ $tipo }}" name="causale" maxlength="500" required value="{{ $aMano ? old('causale') : '' }}"></div>
                    @if ($contributi)
                        <div class="col-md-2"><label class="form-label small mb-1" for="cf_{{ $tipo }}">Codice fiscale</label><input type="text" class="form-control form-control-sm" id="cf_{{ $tipo }}" name="codice_fiscale" maxlength="30" value="{{ $aMano ? old('codice_fiscale') : '' }}"></div>
                        <div class="col-md-2"><label class="form-label small mb-1" for="incassato_{{ $tipo }}">Incassato il</label><input type="date" class="form-control form-control-sm" id="incassato_{{ $tipo }}" name="incassato_il" min="{{ $anno }}-01-01" max="{{ $anno }}-12-31" required value="{{ $aMano ? old('incassato_il') : '' }}"></div>
                    @endif
                    <div class="col-md-2"><label class="form-label small mb-1" for="importo_{{ $tipo }}">Importo</label><input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="importo_{{ $tipo }}" name="importo" required value="{{ $aMano ? old('importo') : '' }}"></div>
                    <div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary">Aggiungi</button></div>
                </form>
                @if ($voci->isNotEmpty())
                    <form method="POST" action="{{ route('elenchi-trasparenza.pubblica', $elenco) }}" class="mt-4">
                        @csrf
                        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="conferma_{{ $tipo }}" name="conferma" value="1" required><label class="form-check-label" for="conferma_{{ $tipo }}">Ho controllato: questi dati possono essere letti da chiunque</label></div>
                        <div class="mb-2"><label class="form-label small mb-1" for="esterno_{{ $tipo }}">Pubblicato altrove? Indirizzo della pagina</label><input type="url" class="form-control form-control-sm" id="esterno_{{ $tipo }}" name="indirizzo_esterno" maxlength="300" placeholder="https://" @required(! $associazione->frontend_pubblico_attivo)><div class="form-text">{{ $associazione->frontend_pubblico_attivo ? 'Lascialo vuoto per pubblicare sul sito.' : 'Il sito pubblico è spento: per pubblicare qui attivalo nei dati dell\'associazione.' }}</div></div>
                        <button type="submit" class="btn btn-success">{{ $associazione->frontend_pubblico_attivo ? 'Pubblica' : 'Segna come pubblicato' }}</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
@endforeach
@endsection
