@if ($gare->isEmpty())
    <p class="text-muted">Nessuna convocazione.</p>
@else
    <div class="list-group mb-3">
        @foreach ($gare as $gara)
            <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2" href="{{ route($rotta, $gara) }}">
                <span>
                    <span class="fw-semibold">{{ $gara->titolo }}</span>
                    @if ($gara->annullata)<span class="badge text-bg-secondary">Annullata</span>@endif
                    <span class="d-block small text-muted">{{ $gara->inizio->format('d/m/Y H:i') }}{{ $gara->luogo ? ' · '.$gara->luogo : '' }}{{ $gara->risultato ? ' · '.$gara->risultato : '' }}</span>
                </span>
                <span class="small text-muted text-end">{{ $gara->presenti_count }} su {{ $gara->convocati_count }}@if ($gara->in_attesa_count > 0)<br>{{ $gara->in_attesa_count }} senza risposta @endif</span>
            </a>
        @endforeach
    </div>
@endif
