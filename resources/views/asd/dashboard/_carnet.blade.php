{{-- Modalità ASD/SSD (issue #83, fase 6): carnet con pochi ingressi o in scadenza, da PanoramicaAsd --}}
<div class="card h-100" data-widget="carnet-esaurimento">
    <div class="card-head pb-3">
        <div>
            <h2>Carnet in esaurimento</h2>
            <div class="sub">Al massimo {{ $carnet['soglia'] }} {{ $carnet['soglia'] === 1 ? 'ingresso residuo' : 'ingressi residui' }}@if ($carnet['giorni_scadenza'] > 0) o scadenza entro {{ $carnet['giorni_scadenza'] }} {{ $carnet['giorni_scadenza'] === 1 ? 'giorno' : 'giorni' }}@endif</div>
        </div>
        <a href="{{ route('carnet.index') }}">Vedi tutti</a>
    </div>
    @if ($carnet['elenco']->isEmpty())
        <div class="panel-empty"><i class="bi bi-check2-circle"></i>Nessun carnet in esaurimento.</div>
    @else
        <ul class="panel-list">
            @foreach ($carnet['elenco'] as $carnetRiga)
                <li data-carnet="{{ $carnetRiga->id }}">
                    <div>
                        <a class="text-body fw-medium" href="{{ route('carnet.show', $carnetRiga) }}">{{ $carnetRiga->socio?->nome }} {{ $carnetRiga->socio?->cognome }}</a>
                        <span class="text-muted small ms-1">{{ $carnetRiga->nome }}</span>
                    </div>
                    <span class="small text-nowrap {{ $carnetRiga->ingressi_residui <= 1 ? 'text-danger' : 'text-warning' }}">
                        {{ $carnetRiga->ingressi_residui }} {{ $carnetRiga->ingressi_residui === 1 ? 'ingresso' : 'ingressi' }}
                        @if ($carnetRiga->data_scadenza !== null)
                            · scade il {{ $carnetRiga->data_scadenza->format('d/m') }}
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
