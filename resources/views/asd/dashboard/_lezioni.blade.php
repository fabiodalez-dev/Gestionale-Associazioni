{{-- Modalità ASD/SSD (issue #83, fase 6): lezioni dei corsi di oggi, da PanoramicaAsd --}}
<div class="card h-100" data-widget="lezioni-oggi">
    <div class="card-head pb-3">
        <div>
            <h2>Lezioni di oggi</h2>
            <div class="sub">Iscritti al corso e presenti registrati</div>
        </div>
        <a href="{{ route('corsi.index') }}">Corsi</a>
    </div>
    @if ($lezioni->isEmpty())
        <div class="panel-empty"><i class="bi bi-calendar2-check"></i>Nessuna lezione in calendario oggi.</div>
    @else
        <ul class="panel-list">
            @foreach ($lezioni as $riga)
                @php $lezione = $riga['evento']; @endphp
                <li data-lezione="{{ $lezione->id }}">
                    <div>
                        <span class="text-muted small me-2">{{ $lezione->data_evento->format('H:i') }}</span>
                        @if ($lezione->corso !== null)
                            <a class="text-body fw-medium" href="{{ route('corsi.show', $lezione->corso) }}">{{ $lezione->corso->nome }}</a>
                        @else
                            <span class="fw-medium">{{ $lezione->titolo }}</span>
                        @endif
                    </div>
                    <span class="d-flex align-items-center gap-2 text-nowrap">
                        <span class="small" data-presenti="{{ $riga['presenti'] }}" data-iscritti="{{ $riga['iscritti'] }}">{{ $riga['presenti'] }} presenti su {{ $riga['iscritti'] }} iscritti</span>
                        @can('checkin', $lezione)
                            <a class="btn btn-sm btn-outline-primary" href="{{ route('checkin-kiosk.show', $lezione) }}" title="Apri il kiosk del check-in"><i class="bi bi-qr-code-scan"></i><span class="visually-hidden">Check-in</span></a>
                        @endcan
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
