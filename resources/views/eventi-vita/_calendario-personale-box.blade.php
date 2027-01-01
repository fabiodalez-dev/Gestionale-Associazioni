{{--
    Box "Calendario personale" (issue #38), condiviso tra area soci e admin.
    Parametri: $tokenAttivo (?CalendarioFeedToken), $urlFeed (?string, il
    token in chiaro c'è solo subito dopo la generazione), $azioneGenera,
    $azioneRevoca (URL delle rotte POST / DELETE).
--}}
<div class="card">
    <div class="card-header"><i class="bi bi-calendar-check me-2"></i>Calendario personale</div>
    <div class="card-body">
        <p class="text-muted small">
            Un indirizzo segreto da aggiungere a Google Calendar, Apple Calendar o Outlook ("Aggiungi calendario da URL"):
            i tuoi impegni con l'associazione si aggiornano da soli. Chi conosce l'indirizzo vede il calendario, quindi non condividerlo.
        </p>

        @if ($urlFeed)
            <div class="alert alert-success small" role="status">
                Copia ora l'indirizzo: per sicurezza non verrà più mostrato. Se lo perdi, generane uno nuovo.
            </div>
            <label for="calendario-personale-url" class="form-label small fw-semibold">Indirizzo del calendario</label>
            <input id="calendario-personale-url" type="text" class="form-control form-control-sm mb-2" value="{{ $urlFeed }}" readonly>
            <a href="{{ preg_replace('#^https?://#', 'webcal://', $urlFeed) }}" class="btn btn-sm btn-primary mb-3">
                <i class="bi bi-calendar-plus me-1"></i>Apri nell'app calendario
            </a>
        @elseif ($tokenAttivo)
            <p class="small mb-3">
                Indirizzo attivo, creato il {{ \App\Support\OraItaliana::di($tokenAttivo->created_at)?->format('d/m/Y') }}.
                @if ($tokenAttivo->last_used_at)
                    Ultima sincronizzazione: {{ \App\Support\OraItaliana::di($tokenAttivo->last_used_at)?->format('d/m/Y H:i') }}.
                @else
                    Non ancora usato.
                @endif
            </p>
        @else
            <p class="small mb-3">Non hai ancora un indirizzo del calendario.</p>
        @endif

        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="{{ $azioneGenera }}">
                @csrf
                <button type="submit" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-arrow-repeat me-1"></i>{{ $tokenAttivo ? 'Rigenera indirizzo' : 'Genera indirizzo' }}
                </button>
            </form>
            @if ($tokenAttivo)
                <form method="POST" action="{{ $azioneRevoca }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger">
                        <i class="bi bi-x-circle me-1"></i>Disattiva
                    </button>
                </form>
            @endif
        </div>
        @if ($tokenAttivo)
            <p class="text-muted small mt-2 mb-0">Rigenerando, il vecchio indirizzo smette subito di funzionare.</p>
        @endif
    </div>
</div>
