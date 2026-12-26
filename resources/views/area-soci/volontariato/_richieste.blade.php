{{-- Turni che altri volontari vogliono cedere. Parametri: $socio, $richieste, $cedibili, $alloStessoOrario --}}
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-arrow-left-right me-2"></i>Cercano un sostituto</div>
    <ul class="list-group list-group-flush">
        @foreach ($richieste as $r)
            @php
                $turno = $r->assegnazione->turno;
                $stessaOra = $alloStessoOrario($r);
                $offribili = $stessaOra->isNotEmpty() ? $stessaOra : $cedibili;
            @endphp
            <li class="list-group-item">
                <strong>{{ $turno->titolo }}</strong> @if ($turno->mansione)<span class="badge bg-secondary">{{ $turno->mansione->nome }}</span>@endif
                <p class="text-muted mb-2">{{ $turno->inizio()->format('d/m/Y H:i') }}–{{ substr((string) $turno->ora_fine, 0, 5) }}, lo lascia {{ $r->assegnazione->socio->nome_completo }}</p>
                @if ($r->sostituto_id === $socio->id)
                    <p class="mb-2">{{ $r->stato === \App\Models\ScambioTurno::PROPOSTO ? 'Hai offerto in cambio '.$r->inCambio->turno->titolo.' del '.$r->inCambio->turno->inizio()->format('d/m/Y').'. Aspetti la risposta.' : 'Hai detto di sì. Manca l\'ok dell\'organizzazione.' }}</p>
                    <form method="POST" action="{{ route('area-soci.volontariato.scambi.lascia', $r) }}">@csrf<button type="submit" class="btn btn-outline-secondary">Mi tiro indietro</button></form>
                @else
                    @if ($stessaOra->isEmpty())
                        <form method="POST" action="{{ route('area-soci.volontariato.scambi.accetta', $r) }}" data-conferma="Prendere questo turno?">@csrf<button type="submit" class="btn btn-primary">Prendo io il turno</button></form>
                    @endif
                    @if ($offribili->isNotEmpty() && $r->stato === \App\Models\ScambioTurno::CERCA)
                        <form method="POST" action="{{ route('area-soci.volontariato.scambi.proponi', $r) }}" class="mt-3">
                            @csrf
                            <label class="form-label" for="in-cambio-{{ $r->id }}">{{ $stessaOra->isEmpty() ? 'Oppure in cambio di un mio turno' : 'A quell\'ora hai già un turno: puoi scambiarli' }}</label>
                            <div class="d-flex flex-wrap gap-2">
                                <select class="form-select w-auto mw-100" id="in-cambio-{{ $r->id }}" name="in_cambio" required>
                                    @foreach ($offribili as $mio)
                                        <option value="{{ $mio->id }}">{{ $mio->turno->titolo }}, {{ $mio->turno->inizio()->format('d/m/Y H:i') }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-outline-primary">Proponi lo scambio</button>
                            </div>
                        </form>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
</div>
