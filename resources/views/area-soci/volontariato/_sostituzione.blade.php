{{-- Sostituto per un mio turno. Parametri: $a (assegnazione), $scambio (richiesta aperta o null), $cedibile --}}
@if ($scambio === null)
    @if ($cedibile)
        <form method="POST" action="{{ route('area-soci.volontariato.sostituto', $a) }}" class="mt-2" data-conferma="Chiedere agli altri volontari di prendere questo turno? Vedranno il tuo nome.">
            @csrf
            <button type="submit" class="btn btn-outline-primary">Cerco un sostituto</button>
        </form>
    @endif
@else
    <div class="alert alert-info mt-2 mb-0">
        @if ($scambio->stato === \App\Models\ScambioTurno::PROPOSTO)
            <p>{{ $scambio->sostituto?->nome_completo }} prende questo turno se tu fai <strong>{{ $scambio->inCambio?->turno?->titolo }}</strong>, {{ $scambio->inCambio?->turno?->inizio()->format('d/m/Y H:i') }}–{{ substr((string) $scambio->inCambio?->turno?->ora_fine, 0, 5) }}.</p>
        @elseif ($scambio->stato === \App\Models\ScambioTurno::DA_APPROVARE)
            <p>{{ $scambio->sostituto?->nome_completo }} può prendere il turno. Manca l'ok dell'organizzazione: fino ad allora resta tuo.</p>
        @else
            <p>Stai cercando un sostituto. Finché nessuno lo prende il turno resta tuo.</p>
        @endif
        <div class="d-flex flex-wrap gap-2">
            @if ($scambio->stato === \App\Models\ScambioTurno::PROPOSTO)
                <form method="POST" action="{{ route('area-soci.volontariato.scambi.accetta-scambio', $scambio) }}">@csrf<input type="hidden" name="in_cambio" value="{{ $scambio->con_assegnazione_id }}"><button type="submit" class="btn btn-primary">Accetto lo scambio</button></form>
                <form method="POST" action="{{ route('area-soci.volontariato.scambi.lascia', $scambio) }}">@csrf<button type="submit" class="btn btn-outline-secondary">No, grazie</button></form>
            @endif
            <form method="POST" action="{{ route('area-soci.volontariato.scambi.annulla', $scambio) }}">@csrf<button type="submit" class="btn btn-outline-secondary">Tengo il turno</button></form>
        </div>
    </div>
@endif
