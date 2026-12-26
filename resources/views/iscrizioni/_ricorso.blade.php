{{-- Ricorso contro il rifiuto: $richiesta, $assemblee (pianificate) --}}
@if ($richiesta->ricorso_chiesto_il)
    <div class="border-start border-3 ps-2 mt-2 small" data-ricorso>
        <strong>Ricorso del {{ $richiesta->ricorso_chiesto_il->timezone('Europe/Rome')->format('d/m/Y') }}</strong>
        @if (filled($richiesta->ricorso_motivi))<div style="white-space: pre-line">{{ $richiesta->ricorso_motivi }}</div>@endif
        @if ($richiesta->ricorsoRiunione)
            <div>In ordine del giorno: @can('view', $richiesta->ricorsoRiunione)<a href="{{ route('riunioni.show', $richiesta->ricorsoRiunione) }}">{{ $richiesta->ricorsoRiunione->titolo }}</a>@else{{ $richiesta->ricorsoRiunione->titolo }}@endcan</div>
        @endif
        @if ($richiesta->ricorso_esito)
            <span class="badge {{ $richiesta->ricorso_esito === \App\Models\RichiestaIscrizione::RICORSO_ACCOLTO ? 'bg-success' : 'bg-secondary' }}">{{ ucfirst($richiesta->ricorso_esito) }} il {{ $richiesta->ricorso_deciso_il?->format('d/m/Y') }}</span>
        @else
            @can('gestisci', $richiesta)
                {{-- Di nuovo se l'assemblea scelta è annullata o si è chiusa senza decidere --}}
                @php $daPortare = $richiesta->ricorsoRiunione?->stato !== \App\Models\Riunione::STATO_PIANIFICATA && auth()->user()?->can('viewAny', \App\Models\Riunione::class); @endphp
                @if ($daPortare && $assemblee->isNotEmpty())
                    <form method="POST" action="{{ route('richieste-iscrizione.ricorso.odg', $richiesta) }}" class="d-flex flex-wrap gap-1 my-1">
                        @csrf
                        <select name="riunione_id" class="form-select form-select-sm w-auto" aria-label="Assemblea" required>
                            @foreach ($assemblee as $assemblea)
                                <option value="{{ $assemblea->id }}">{{ $assemblea->titolo }} ({{ $assemblea->data_ora?->format('d/m/Y') }})</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm btn-outline-primary">Metti all'ordine del giorno</button>
                    </form>
                @elseif ($daPortare)
                    <div class="text-muted">Per portarlo in assemblea, prima pianificane una in <a href="{{ route('riunioni.index') }}">Riunioni e assemblee</a>.</div>
                @endif
                <form method="POST" action="{{ route('richieste-iscrizione.ricorso.esito', $richiesta) }}" class="d-flex flex-wrap gap-1 my-1" data-conferma="Registrare l'esito? {{ $richiesta->esitoDaComunicare() ? 'Il richiedente non ha un\'email: comunicalo tu.' : 'Il richiedente lo riceve via email.' }}">
                    @csrf
                    <select name="esito" class="form-select form-select-sm w-auto" aria-label="Esito del ricorso" required>
                        <option value="">Esito…</option>
                        <option value="{{ \App\Models\RichiestaIscrizione::RICORSO_ACCOLTO }}">Accolto</option>
                        <option value="{{ \App\Models\RichiestaIscrizione::RICORSO_RESPINTO }}">Respinto</option>
                    </select>
                    <input type="date" name="data" class="form-control form-control-sm w-auto" aria-label="Data della decisione" value="{{ now('Europe/Rome')->toDateString() }}" required>
                    <button type="submit" class="btn btn-sm btn-outline-primary">Registra esito</button>
                </form>
            @endcan
        @endif
    </div>
@elseif ($richiesta->isRifiutata() && $richiesta->ricorso_entro)
    @can('gestisci', $richiesta)
        {{-- Il termine conta sul giorno in cui è arrivato: si può scrivere anche dopo --}}
        <details class="small mt-1">
            <summary>Ricorso arrivato a mano o per posta (entro il {{ $richiesta->ricorso_entro->format('d/m/Y') }})</summary>
            <form method="POST" action="{{ route('richieste-iscrizione.ricorso.ricevuto', $richiesta) }}" class="d-flex flex-wrap gap-1 my-1">
                @csrf
                <input type="date" name="ricevuto_il" class="form-control form-control-sm w-auto" aria-label="Giorno in cui è arrivato il ricorso" min="{{ $richiesta->gestita_at?->timezone('Europe/Rome')->toDateString() }}" max="{{ min(now('Europe/Rome')->toDateString(), $richiesta->ricorso_entro->toDateString()) }}" required>
                <input type="text" name="motivi" class="form-control form-control-sm w-auto" aria-label="Motivi del ricorso" placeholder="Motivi (facoltativi)" maxlength="3000">
                <button type="submit" class="btn btn-sm btn-outline-primary">Registra il ricorso</button>
            </form>
        </details>
    @endcan
@endif
