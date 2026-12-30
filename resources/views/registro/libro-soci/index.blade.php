@extends('layouts.app')

@section('title', 'Libro soci')

@section('content')
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-book me-2"></i>Libro soci</h1>
    <div class="btn-toolbar mb-2 mb-md-0 gap-2">
        <a href="{{ route('libro-soci.pdf', array_filter(['anno' => $anno])) }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-file-pdf me-1"></i>Esporta PDF
        </a>
        <a href="{{ route('libro-soci.excel', array_filter(['anno' => $anno])) }}" class="btn btn-outline-success btn-sm">
            <i class="bi bi-file-earmark-excel me-1"></i>Esporta Excel
        </a>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#campiLibro" aria-expanded="false" aria-controls="campiLibro">
            <i class="bi bi-ui-checks me-1"></i>Scegli i campi
        </button>
    </div>
</div>

{{-- Export con meno campi (#207): si riparte sempre da tutti, la scelta non si ricorda --}}
<div class="collapse" id="campiLibro">
    <form method="GET" action="{{ route('libro-soci.pdf') }}" class="card card-body mb-3" autocomplete="off">
        <input type="hidden" name="scelta" value="1">
        @if ($anno !== null)<input type="hidden" name="anno" value="{{ $anno }}">@endif
        <fieldset>
            <legend class="h6">Campi da esportare{{ $anno !== null ? ' per il '.$anno : '' }}</legend>
            <p class="text-muted small mb-2">Numero progressivo con l'anno, cognome, nome e data di ammissione ci sono sempre. Se togli un campo, il file porta la scritta «Estratto».</p>
            <div class="row g-1">
                @foreach (\App\Services\Registro\CampiLibroSoci::CAMPI as $campo => $etichetta)
                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="dropdown-item">
                            <input class="form-check-input mt-0" type="checkbox" name="campi[]" value="{{ $campo }}" checked>
                            {{ $etichetta }}
                        </label>
                    </div>
                @endforeach
            </div>
        </fieldset>
        <div class="alert alert-warning mt-2 mb-0" id="avvisoCessati" role="status" hidden>
            Il libro comprende anche chi non è più socio: senza stato e cessazione sembrerebbe un socio di oggi. Il file lo segnala in alto.
        </div>
        <div class="d-flex gap-2 flex-wrap mt-3">
            <button type="submit" class="btn btn-primary"><i class="bi bi-file-pdf me-1"></i>PDF con questi campi</button>
            <button type="submit" formaction="{{ route('libro-soci.excel') }}" class="btn btn-outline-primary"><i class="bi bi-file-earmark-excel me-1"></i>Excel con questi campi</button>
        </div>
    </form>
</div>

<p class="text-muted">
    Registro cronologico ufficiale dei soci ammessi, con numero progressivo di iscrizione per anno,
    delibera di ammissione e data/motivo di cessazione. Vista di sola lettura generata dai dati correnti.
</p>

<form method="GET" action="{{ route('libro-soci.index') }}" class="row g-2 mb-3">
    <div class="col-md-3">
        <select class="form-select" name="anno" data-invio-automatico>
            <option value="">Tutti gli anni</option>
            @foreach ($anni as $a)
                <option value="{{ $a }}" @selected($anno === $a)>{{ $a }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3">
        <button type="submit" class="btn btn-outline-primary">Filtra</button>
    </div>
</form>

@forelse ($perAnno as $annoGruppo => $righeAnno)
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between">
            <span><strong>Anno {{ $annoGruppo }}</strong></span>
            <span>{{ count($righeAnno) }} {{ count($righeAnno) === 1 ? 'iscrizione' : 'iscrizioni' }}</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>N.</th>
                        <th>Socio</th>
                        <th>Codice Fiscale</th>
                        <th>Data di nascita</th>
                        <th>Ammissione</th>
                        <th>Delibera</th>
                        <th>Stato</th>
                        <th>Cessazione</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($righeAnno as $riga)
                        @php
                            /** @var \App\Models\Socio $socio */
                            $socio = $riga['socio'];
                            /** @var \App\Models\Cessazione|null $cessazione */
                            $cessazione = $riga['cessazione'];
                        @endphp
                        <tr>
                            <td><strong>{{ $riga['progressivo'] }}/{{ $riga['anno'] }}</strong></td>
                            <td>
                                <a href="{{ route('soci.show', $socio) }}">{{ $socio->cognome }} {{ $socio->nome }}</a>
                                <small class="text-muted d-block">Socio n. {{ $socio->numero_socio }}</small>
                            </td>
                            <td>{{ $socio->codice_fiscale ?: '—' }}</td>
                            <td>{{ $socio->data_nascita?->format('d/m/Y') ?? '—' }}</td>
                            <td>{{ $socio->data_iscrizione?->format('d/m/Y') }}</td>
                            <td>
                                @if (filled($riga['delibera_numero']))
                                    n. {{ $riga['delibera_numero'] }}
                                    @if ($riga['delibera_data']) <small class="text-muted">del {{ $riga['delibera_data']->format('d/m/Y') }}</small> @endif
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge bg-{{ $socio->stato === \App\Models\Socio::STATO_ATTIVO ? 'success' : ($cessazione !== null ? 'danger' : 'secondary') }}">{{ $socio->stato }}</span>
                            </td>
                            <td>
                                @if ($cessazione !== null)
                                    {{ $cessazione->data?->format('d/m/Y') }}
                                    <small class="text-muted d-block">{{ ucfirst($cessazione->tipo) }}@if (filled($cessazione->motivo)) — {{ \Illuminate\Support\Str::limit($cessazione->motivo, 60) }}@endif</small>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@empty
    <div class="card">
        <div class="card-body text-center text-muted py-5">
            <i class="bi bi-book fs-3 d-block mb-2"></i>
            Il libro soci è vuoto: nessun socio ammesso{{ $anno !== null ? ' nell\'anno '.$anno : '' }}.
        </div>
    </div>
@endforelse
@include('registro._registri-archiviati')
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    const modulo = document.querySelector('#campiLibro form');
    const casella = (campo) => modulo.querySelector('[value="' + campo + '"]');
    modulo.addEventListener('change', function () {
        document.getElementById('avvisoCessati').hidden = casella('stato').checked || casella('cessazione').checked;
    });
})();
</script>
@endpush
