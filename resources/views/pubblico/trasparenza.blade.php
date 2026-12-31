@extends('pubblico.layouts.app')

@section('title', __('Trasparenza — ').$associazione->nome)

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Trasparenza'), 'url' => route('pubblico.trasparenza', $associazione->slug)],
    ]])

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><i class="bi bi-journal-check me-2"></i>{{ __('Trasparenza') }}</h1>
        <a href="{{ route('pubblico.home.show', $associazione->slug) }}" class="small">{{ __('Torna alla home') }}</a>
    </div>

    @if ($gruppi->isNotEmpty() || $elenchi->isNotEmpty() || $indicatori !== [])
        <p class="small text-muted mb-4">
            {{ __('Elenco scaricabile:') }}
            <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'csv']) }}">{{ __('CSV') }}</a> ·
            <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'json']) }}">{{ __('JSON') }}</a>
            @if ($elenchi->isNotEmpty())· <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'elenchi']) }}">{{ __('Contributi e compensi (CSV)') }}</a>@endif
            @if ($indicatori !== [])· <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'indicatori']) }}">{{ __('Risultati dei progetti (CSV)') }}</a>@endif
        </p>
    @endif

    @foreach ($elenchi as $elenco)
        @php $contributi = $elenco->tipo === \App\Models\ElencoTrasparenza::CONTRIBUTI; @endphp
        <section class="mb-4" data-elenco="{{ $elenco->tipo }}-{{ $elenco->anno }}">
            <h2 class="h5 mb-3"><i class="bi bi-cash-coin me-2"></i>{{ $contributi ? __('Contributi pubblici ricevuti nel :anno', ['anno' => $elenco->anno]) : __('Compensi del :anno', ['anno' => $elenco->anno]) }}</h2>
            <p class="small text-muted">{{ $associazione->nome }}@if ($associazione->codice_fiscale), {{ __('codice fiscale') }} {{ $associazione->codice_fiscale }}@endif</p>
            <div class="card"><div class="table-responsive"><table class="table mb-0">
                <thead><tr><th>{{ $contributi ? __('Ente') : __('Carica o persona') }}</th><th>{{ __('Causale') }}</th>@if ($contributi)<th>{{ __('Incassato il') }}</th>@endif<th class="text-end">{{ __('Importo') }}</th></tr></thead>
                <tbody>@foreach ($elenco->voci as $voce)
                    <tr><td>{{ $voce->soggetto }}@if ($contributi && $voce->codice_fiscale)<div class="small text-muted">{{ $voce->codice_fiscale }}</div>@endif</td><td>{{ $voce->causale }}</td>@if ($contributi)<td>{{ $voce->incassato_il?->format('d/m/Y') }}</td>@endif<td class="text-end">{{ number_format((float) $voce->importo, 2, ',', '.') }} €</td></tr>
                @endforeach</tbody>
            </table></div></div>
        </section>
    @endforeach

    @if ($indicatori !== [])
        <section class="mb-4">
            <h2 class="h5 mb-3"><i class="bi bi-graph-up-arrow me-2" aria-hidden="true"></i>{{ __('Risultati dei progetti') }}</h2>
            <div class="card"><div class="table-responsive"><table class="table mb-0">
                <thead><tr><th>{{ __('Progetto') }}</th><th>{{ __('Risultato') }}</th><th class="text-end">{{ __('Raggiunto') }}</th><th class="text-end">{{ __('Previsto') }}</th><th>{{ __('Aggiornato al') }}</th></tr></thead>
                <tbody>@foreach ($indicatori as $riga)
                    <tr><td>{{ $riga['progetto'] }}</td><td>{{ $riga['risultato'] }}</td><td class="text-end">{{ \App\Models\IndicatoreProgetto::numero($riga['raggiunto']) }} {{ $riga['unita'] }}</td><td class="text-end">{{ $riga['previsto'] === null ? '—' : \App\Models\IndicatoreProgetto::numero($riga['previsto']).' '.$riga['unita'] }}</td><td>{{ $riga['aggiornato_al'] === null ? '—' : \Illuminate\Support\Carbon::parse($riga['aggiornato_al'])->format('d/m/Y') }}</td></tr>
                @endforeach</tbody>
            </table></div></div>
        </section>
    @endif

    @if ($gruppi->isEmpty() && $elenchi->isEmpty() && $indicatori === [])
        <div class="text-center text-muted py-5">
            <i class="bi bi-journal-check display-5 d-block mb-2"></i>
            {{ __('Nessun documento pubblicato al momento.') }}
        </div>
    @else
        @foreach ($gruppi as $categoria => $righe)
            <section class="mb-4">
                <h2 class="h5 mb-3 text-capitalize">
                    <i class="bi bi-folder2-open me-2"></i>{{ $categoria === 'bilancio' ? __('Bilanci') : __(ucfirst($categoria)) }}
                </h2>
                <div class="card">
                    <ul class="list-group list-group-flush">
                        @foreach ($righe as $riga)
                            <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <strong>{{ $riga['titolo'] }}</strong>
                                    @if ($riga['descrizione'] !== '')
                                        <div class="small text-muted">{{ $riga['descrizione'] }}</div>
                                    @endif
                                    <div class="small text-muted">
                                        @if ($riga['dimensione_kb'])
                                            {{ __(':riga KB', ['riga' => number_format($riga['dimensione_kb'], 0, ',', '.')]) }} ·
                                        @endif
                                        {{ $riga['pubblicato_il'] ? \Illuminate\Support\Carbon::parse($riga['pubblicato_il'])->format('d/m/Y') : '' }}
                                    </div>
                                </div>
                                <div class="d-flex gap-2">
                                    @if ($riga['apri'] !== null)
                                        <a href="{{ $riga['apri'] }}" class="btn btn-sm btn-primary" target="_blank" rel="noopener" aria-label="{{ __('Apri') }} {{ $riga['titolo'] }}">
                                            <i class="bi bi-eye me-1" aria-hidden="true"></i>{{ __('Apri') }}
                                        </a>
                                    @endif
                                    <a href="{{ $riga['url'] }}" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-download me-1"></i>{{ __('Scarica') }}
                                    </a>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endforeach
    @endif
@endsection
