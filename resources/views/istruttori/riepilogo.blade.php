@extends('layouts.app')

@section('title', 'Riepilogo compensi istruttori - '.session('app_name', config('app.name')))

@php
    /** @var \App\Services\Istruttori\RiepilogoCompensi $riepilogo */
    /** @var \App\Settings\CompensiIstruttoriSettings $impostazioni */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $oreFmt = fn ($valore) => rtrim(rtrim(number_format((float) $valore, 2, ',', '.'), '0'), ',');
    $periodo = ['dal' => $riepilogo->dal->toDateString(), 'al' => $riepilogo->al->toDateString()];
    $conAvvisi = $righe->filter(fn ($r) => $r['avvisi'] !== [])->count();
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-calculator me-2"></i>Riepilogo compensi istruttori</h1>
            <p class="text-muted mb-0">Ore e compensi per istruttore nel periodo; gli avvisi guardano il totale dell'anno {{ $riepilogo->anno }}.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('istruttori.index') }}" class="btn btn-outline-secondary"><i class="bi bi-person-video3 me-1"></i>Istruttori</a>
            <a href="{{ route('istruttori.riepilogo.csv', $periodo) }}" class="btn btn-outline-primary"><i class="bi bi-filetype-csv me-1"></i>Esporta CSV</a>
        </div>
    </div>

    <form method="GET" action="{{ route('istruttori.riepilogo') }}" class="row g-2 align-items-end mb-3">
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="dal">Dal</label>
            <input type="date" class="form-control form-control-sm" id="dal" name="dal" value="{{ $periodo['dal'] }}">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="al">Al</label>
            <input type="date" class="form-control form-control-sm" id="al" name="al" value="{{ $periodo['al'] }}">
        </div>
        <div class="col-12 col-md-2">
            <button type="submit" class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel me-1"></i>Aggiorna</button>
        </div>
    </form>

    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Istruttori</div>
                <div class="fs-4 fw-semibold">{{ $righe->count() }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Ore nel periodo</div>
                <div class="fs-4 fw-semibold">{{ $oreFmt($totaleOre) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Compensi nel periodo</div>
                <div class="fs-4 fw-semibold">{{ $euro($totaleCompenso) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Vicini o oltre una soglia</div>
                <div class="fs-4 fw-semibold {{ $conAvvisi > 0 ? 'text-danger' : '' }}">{{ $conAvvisi }}</div>
            </div></div>
        </div>
    </div>

    @if ($righe->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-clock-history me-1"></i>Nessuna ora registrata nel periodo né nell'anno {{ $riepilogo->anno }}.
        </div>
    @else
        <div class="table-responsive mb-4">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Istruttore</th>
                        <th class="text-end">Ore nel periodo</th>
                        <th class="text-end">Compenso nel periodo</th>
                        <th class="text-end">Totale {{ $riepilogo->anno }}</th>
                        <th>Soglie</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($righe as $riga)
                        <tr>
                            <td>
                                <a href="{{ route('istruttori.show', ['istruttore' => $riga['istruttore'], 'anno' => $riepilogo->anno]) }}" class="fw-semibold">{{ $riga['istruttore']->nome_completo }}</a>
                                @if ($riga['istruttore']->disciplina)
                                    <div class="small text-muted">{{ $riga['istruttore']->disciplina }}</div>
                                @endif
                            </td>
                            <td class="text-end">{{ $oreFmt($riga['ore']) }}</td>
                            <td class="text-end text-nowrap">{{ $euro($riga['compenso']) }}</td>
                            <td class="text-end text-nowrap fw-semibold">{{ $euro($riga['totale_anno']) }}</td>
                            <td>
                                @forelse ($riga['avvisi'] as $avviso)
                                    @if ($avviso['stato'] === 'oltre')
                                        <span class="badge bg-danger" title="{{ $avviso['etichetta'] }}: {{ $euro($avviso['importo']) }}">Oltre {{ mb_strtolower($avviso['etichetta']) }}</span>
                                    @else
                                        <span class="badge bg-warning text-dark" title="{{ $avviso['etichetta'] }}: {{ $euro($avviso['importo']) }}">Vicino a {{ mb_strtolower($avviso['etichetta']) }}</span>
                                    @endif
                                @empty
                                    <span class="text-muted small">—</span>
                                @endforelse
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Totale</td>
                        <td class="text-end">{{ $oreFmt($totaleOre) }}</td>
                        <td class="text-end text-nowrap">{{ $euro($totaleCompenso) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif

    <div class="card">
        <div class="card-header bg-white fw-semibold"><i class="bi bi-sliders me-1"></i>Soglie dei compensi</div>
        <div class="card-body">
            <p class="small text-muted">
                Valori predefiniti modificabili: {{ $euro(\App\Settings\CompensiIstruttoriSettings::SOGLIA_CONTRIBUTI_DEFAULT) }} per i contributi e {{ $euro(\App\Settings\CompensiIstruttoriSettings::SOGLIA_FISCALE_DEFAULT) }} per la parte fiscale, ripresi dalla Riforma dello Sport al momento del rilascio: la norma può cambiare, quindi verifica i valori in vigore con chi segue la contabilità. Il totale considera solo i compensi registrati in questo gestionale, non quelli pagati da altri enti. Una soglia a zero non dà avvisi.
            </p>
            @can('gestisciSoglie', App\Models\Istruttore::class)
                <form method="POST" action="{{ route('istruttori.soglie.update') }}" class="row g-2 align-items-end">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="dal" value="{{ $periodo['dal'] }}">
                    <input type="hidden" name="al" value="{{ $periodo['al'] }}">
                    <div class="col-12 col-md-3">
                        <label class="form-label small mb-1" for="soglia_contributi">Soglia contributi (€/anno)</label>
                        <input type="number" step="0.01" min="0" class="form-control form-control-sm @error('soglia_contributi') is-invalid @enderror" id="soglia_contributi" name="soglia_contributi" required
                               value="{{ old('soglia_contributi', number_format($impostazioni->soglia_contributi, 2, '.', '')) }}">
                        @error('soglia_contributi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small mb-1" for="soglia_fiscale">Soglia fiscale (€/anno)</label>
                        <input type="number" step="0.01" min="0" class="form-control form-control-sm @error('soglia_fiscale') is-invalid @enderror" id="soglia_fiscale" name="soglia_fiscale" required
                               value="{{ old('soglia_fiscale', number_format($impostazioni->soglia_fiscale, 2, '.', '')) }}">
                        @error('soglia_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small mb-1" for="percentuale_avviso">Avvisa dal (% della soglia)</label>
                        <input type="number" step="1" min="1" max="100" class="form-control form-control-sm @error('percentuale_avviso') is-invalid @enderror" id="percentuale_avviso" name="percentuale_avviso" required
                               value="{{ old('percentuale_avviso', $impostazioni->percentuale_avviso) }}">
                        @error('percentuale_avviso')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-md-3">
                        <button type="submit" class="btn btn-sm btn-primary w-100"><i class="bi bi-save me-1"></i>Salva soglie</button>
                    </div>
                </form>
            @else
                <ul class="small mb-0">
                    <li>Soglia contributi: {{ $euro($impostazioni->soglia_contributi) }}</li>
                    <li>Soglia fiscale: {{ $euro($impostazioni->soglia_fiscale) }}</li>
                    <li>Avviso dal {{ $impostazioni->percentuale_avviso }}% della soglia</li>
                </ul>
            @endcan
        </div>
    </div>
@endsection
