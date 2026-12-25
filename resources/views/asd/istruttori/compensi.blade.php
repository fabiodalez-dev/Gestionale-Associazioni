@extends('layouts.app')

@section('title', \App\Support\ParolaDocente::in('Compensi istruttori ').$anno.' - '.session('app_name', config('app.name')))

@section('content')
@php
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $badgeSoglia = [
        \App\Services\Asd\RiepilogoCompensi::STATO_SOTTO => ['bg-light text-dark border', 'Sotto'],
        \App\Services\Asd\RiepilogoCompensi::STATO_VICINA => ['bg-warning', 'Vicina'],
        \App\Services\Asd\RiepilogoCompensi::STATO_SUPERATA => ['bg-danger', 'Superata'],
    ];
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        @can('viewAny', \App\Models\Istruttore::class)<div class="small text-muted"><a href="{{ route('istruttori.index') }}">{{ \App\Support\ParolaDocente::in('Istruttori') }}</a></div>@endcan
        <h1 class="h2"><i class="bi bi-cash-stack me-2"></i>Compensi {{ $anno }}</h1>
        <p class="text-muted mb-0">Per anno solare: pagato = compensi con data di pagamento nell'anno; da pagare = liquidati e non ancora pagati.</p>
    </div>
    <a href="{{ route('compensi-istruttori.export', ['anno' => $anno]) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Esporta CSV</a>
</div>

<form method="GET" action="{{ route('compensi-istruttori.index') }}" class="row g-2 mb-3">
    <div class="col-auto">
        <label class="visually-hidden" for="filtroAnnoCompensi">Anno</label>
        <select class="form-select" id="filtroAnnoCompensi" name="anno" data-invio-automatico>
            @foreach ($anni as $a)
                <option value="{{ $a }}" @selected($a === $anno)>{{ $a }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-outline-primary">Mostra</button>
    </div>
</form>

@if ($soglie === [] && \App\Support\ModalitaAsdAttiva::per(session('associazione_id')))
    <div class="alert alert-light border small">
        Nessuna soglia configurata. Gli importi di riferimento (da far verificare al consulente) si impostano in
        @if ($puoConfigurare)
            <a href="{{ route('configurazioni.index', ['section' => 'asd']) }}">Configurazione › Modalità ASD/SSD</a>.
        @else
            Configurazione › Modalità ASD/SSD, da un amministratore.
        @endif
    </div>
@elseif ($soglie !== [])
    <p class="small text-muted">
        Soglie di riferimento dell'associazione, da far verificare al consulente:
        @foreach ($soglie as $soglia){{ $soglia['etichetta'] }} {{ $euro($soglia['importo']) }}@if (! $loop->last) · @endif @endforeach.
        "Vicina" = pagato oltre il {{ $percentualeAvviso }}% della soglia, o soglia superata pagando anche i compensi in attesa. Contano anche i rimborsi forfettari da volontario sportivo.
    </p>
@endif

<div class="table-responsive mb-4">
    <table class="table table-hover align-middle mb-0">
        <thead>
            <tr>
                <th>{{ \App\Support\ParolaDocente::in('Istruttore') }}</th>
                <th class="text-end">Pagato</th>
                <th class="text-end">Da pagare</th>
                @foreach ($soglie as $soglia)
                    <th>{{ $soglia['etichetta'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($righe as $riga)
                <tr>
                    <td>
                        @if ($riga['istruttore']->trashed())
                            {{ $riga['istruttore']->nome_completo }} <span class="badge bg-secondary">Eliminato</span>
                        @elseif (auth()->user()->can('view', $riga['istruttore']))
                            <a href="{{ route('istruttori.show', $riga['istruttore']) }}">{{ $riga['istruttore']->nome_completo }}</a>
                        @else
                            {{ $riga['istruttore']->nome_completo }}
                        @endif
                    </td>
                    <td class="text-end text-nowrap">{{ $euro($riga['pagato']) }}@if ($riga['rimborsi'] > 0)<div class="small text-muted">più {{ $euro($riga['rimborsi']) }} di rimborsi forfettari</div>@endif</td>
                    <td class="text-end text-nowrap">{{ $riga['da_pagare'] > 0 ? $euro($riga['da_pagare']) : '—' }}</td>
                    @foreach ($riga['soglie'] as $soglia)
                        <td><span class="badge {{ $badgeSoglia[$soglia['stato']][0] }}" data-stato-soglia="{{ $soglia['stato'] }}">{{ $badgeSoglia[$soglia['stato']][1] }}</span></td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ 3 + count($soglie) }}" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>Nessun compenso nel {{ $anno }}.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

@if ($compensi->isNotEmpty())
    <h2 class="h5">Compensi dell'anno</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>{{ \App\Support\ParolaDocente::in('Istruttore') }}</th><th>Periodo</th><th class="text-end">Totale</th><th>Pagamento</th></tr></thead>
            <tbody>
                @foreach ($compensi as $compenso)
                    <tr>
                        <td>{{ $compenso->istruttore?->nome_completo ?? '—' }}</td>
                        <td class="text-nowrap"><a href="{{ route('compensi-istruttori.show', $compenso) }}">{{ $compenso->periodo_dal->format('d/m/Y') }} – {{ $compenso->periodo_al->format('d/m/Y') }}</a></td>
                        <td class="text-end text-nowrap">{{ $euro($compenso->importo_totale) }}</td>
                        <td>
                            @if ($compenso->isPagato())
                                <span class="badge bg-success">Pagato il {{ $compenso->data_pagamento->format('d/m/Y') }}</span>
                            @else
                                <span class="badge bg-warning">Da pagare</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
