{{-- Carnet in esaurimento (issue #102): card della bacheca, solo in vista
     tenant con la modalità ASD/SSD (#116), per chi vede i carnet e solo se
     ce ne sono. Autonoma: calcola i propri dati come gli altri widget della
     bacheca. --}}
@php
    $vedeCarnetDashboard = \App\Models\Carnet::currentAssociazioneId() !== null
        && \App\Support\ModalitaSportiva::attiva()
        && (auth()->user()?->can('viewAny', \App\Models\Carnet::class) ?? false);
    $carnetDashboard = $vedeCarnetDashboard
        ? \App\Models\Carnet::query()
            ->inEsaurimento()
            ->whereHas('socio', fn ($q) => $q->where('stato', \App\Models\Socio::STATO_ATTIVO))
            ->with('socio')
            ->orderByRaw('carnet.ingressi_totali - carnet.ingressi_usati')
            ->orderBy('carnet.data_scadenza')
            ->limit(11)
            ->get()
        : collect();
@endphp

@if ($carnetDashboard->isNotEmpty())
    <!-- widget:carnet-in-esaurimento -->
    <div class="card mb-4">
        <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
            <span><i class="bi bi-ticket-perforated me-1 text-primary"></i>Carnet in esaurimento</span>
            <span class="badge bg-secondary">{{ $carnetDashboard->count() > 10 ? '10+' : $carnetDashboard->count() }}</span>
        </div>
        <div class="card-body p-0">
            <ul class="list-group list-group-flush">
                @foreach ($carnetDashboard->take(10) as $c)
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <div>
                            <a href="{{ route('soci.show', ['socio' => $c->socio, 'tab' => 'carnet']) }}" class="fw-semibold text-decoration-none">
                                {{ $c->socio?->cognome }} {{ $c->socio?->nome }}
                            </a>
                            <div class="text-muted small">Carnet da {{ $c->ingressi_totali }}{{ $c->data_scadenza ? ', scade il '.$c->data_scadenza->format('d/m/Y') : '' }}</div>
                        </div>
                        @if ($c->isEsaurito())
                            <span class="badge bg-danger">Esaurito</span>
                        @else
                            <span class="badge bg-warning text-dark">{{ $c->ingressiRimasti() }} {{ $c->ingressiRimasti() === 1 ? 'ingresso' : 'ingressi' }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
    <!-- /widget:carnet-in-esaurimento -->
@endif
