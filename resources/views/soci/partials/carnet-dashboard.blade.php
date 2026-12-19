{{-- Carnet in esaurimento (#102, soglie configurabili dalla #115): card
     della bacheca. I dati arrivano da App\Services\Dashboard\CarnetDashboard,
     che li calcola solo in vista tenant, per chi vede i carnet e solo se ce
     ne sono. Riceve: $dati. --}}
<!-- widget:carnet-in-esaurimento -->
<div class="card mb-4">
    <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-ticket-perforated me-1 text-primary"></i>Carnet in esaurimento</span>
        <span class="badge bg-secondary">{{ $dati['elenco']->count() + $dati['altri'] }}</span>
    </div>
    <div class="card-body p-0">
        <ul class="list-group list-group-flush">
            @foreach ($dati['elenco'] as $riga)
                @php $c = $riga['carnet']; @endphp
                <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0">
                        <a href="{{ route('soci.show', ['socio' => $c->socio, 'tab' => 'carnet']) }}" class="fw-semibold text-decoration-none">
                            {{ $c->socio?->cognome }} {{ $c->socio?->nome }}
                        </a>
                        <div class="text-muted small">Carnet da {{ $c->ingressi_totali }}{{ $c->data_scadenza ? ', scade il '.$c->data_scadenza->format('d/m/Y') : '' }}</div>
                    </div>
                    <span class="d-flex flex-column align-items-end gap-1 text-nowrap">
                        @if ($riga['rimasti'] === 0)
                            <span class="badge bg-danger">Esaurito</span>
                        @else
                            <span class="badge {{ $riga['pochi_ingressi'] ? 'bg-warning text-dark' : 'bg-light text-dark border' }}">{{ $riga['rimasti'] }} {{ $riga['rimasti'] === 1 ? 'ingresso' : 'ingressi' }}</span>
                        @endif
                        @if ($riga['scade_presto'])
                            @php $giorniAllaScadenza = (int) now()->startOfDay()->diffInDays($c->data_scadenza, false); @endphp
                            <span class="small text-warning">{{ $giorniAllaScadenza === 0 ? 'scade oggi' : 'scade tra '.$giorniAllaScadenza.' gg' }}</span>
                        @endif
                    </span>
                </li>
            @endforeach
            @if ($dati['altri'] > 0)
                <li class="list-group-item text-muted small">… e altri {{ $dati['altri'] }}.</li>
            @endif
        </ul>
    </div>
</div>
<!-- /widget:carnet-in-esaurimento -->
