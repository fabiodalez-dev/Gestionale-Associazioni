@extends('layouts.app')

@section('title', 'Prenotazioni spazi - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-calendar-week me-2"></i>Prenotazioni spazi</h1>
            <p class="text-muted mb-0">Calendario settimanale e prenotazioni interne</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('spazi.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-door-open me-1"></i>Spazi
            </a>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#prenotazioneModal"
                    id="btnNuovaPrenotazione" @disabled($spazi->isEmpty())>
                <i class="bi bi-plus-lg me-1"></i>Nuova prenotazione
            </button>
        </div>
    </div>

    @if ($spazi->isEmpty())
        <div class="alert alert-info">
            Non ci sono spazi censiti. <a href="{{ route('spazi.index') }}">Crea uno spazio</a> per gestire le prenotazioni.
        </div>
    @else
        {{-- Selettore spazio + navigazione settimana --}}
        <form method="GET" action="{{ route('spazi.prenotazioni.index') }}" class="row g-2 mb-3 align-items-end">
            <div class="col-12 col-md-4">
                <label for="spazioSelect" class="form-label">Spazio</label>
                <select name="spazio" id="spazioSelect" class="form-select" data-invio-automatico>
                    @foreach ($spazi as $sp)
                        <option value="{{ $sp->id }}" @selected($spazioSelezionato && $spazioSelezionato->id === $sp->id)>{{ $sp->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <label for="settimanaInput" class="form-label">Settimana</label>
                <input type="date" name="settimana" id="settimanaInput" class="form-control"
                       value="{{ $inizioSettimana->format('Y-m-d') }}" data-invio-automatico>
            </div>
            <div class="col-auto">
                @php
                    $settimanaPrec = $inizioSettimana->copy()->subWeek()->format('Y-m-d');
                    $settimanaSucc = $inizioSettimana->copy()->addWeek()->format('Y-m-d');
                    $spazioId = $spazioSelezionato?->id;
                @endphp
                <a class="btn btn-outline-secondary" href="{{ route('spazi.prenotazioni.index', ['spazio' => $spazioId, 'settimana' => $settimanaPrec]) }}"><i class="bi bi-chevron-left"></i></a>
                <a class="btn btn-outline-secondary" href="{{ route('spazi.prenotazioni.index', ['spazio' => $spazioId, 'settimana' => \App\Support\OraItaliana::oggi()->format('Y-m-d')]) }}">Oggi</a>
                <a class="btn btn-outline-secondary" href="{{ route('spazi.prenotazioni.index', ['spazio' => $spazioId, 'settimana' => $settimanaSucc]) }}"><i class="bi bi-chevron-right"></i></a>
            </div>
        </form>

        {{-- Calendario settimanale per lo spazio selezionato --}}
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-grid-3x3 me-1"></i>
                {{ $spazioSelezionato?->nome }} — settimana dal {{ $inizioSettimana->format('d/m/Y') }} al {{ $fineSettimana->format('d/m/Y') }}
            </div>
            <div class="table-responsive">
                <table class="table table-bordered mb-0 text-center align-top" data-no-schede>
                    <thead>
                        <tr>
                            @foreach ($giorniSettimana as $giorno)
                                @php $motivoChiuso = $giorniChiusiSettimana[$giorno->format('Y-m-d')] ?? null; @endphp
                                <th @class(['table-warning' => $giorno->isSameDay(\App\Support\OraItaliana::oggi()) && ! $motivoChiuso, 'table-secondary text-muted giorno-chiuso' => $motivoChiuso]) style="width: 14.28%">
                                    {{ ucfirst($giorno->locale('it')->isoFormat('ddd')) }}<br>
                                    <span class="small text-muted">{{ $giorno->format('d/m') }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            @foreach ($giorniSettimana as $giorno)
                                @php
                                    $delGiorno = $prenotazioniPerGiorno->get($giorno->format('Y-m-d'), collect());
                                    $motivoChiuso = $giorniChiusiSettimana[$giorno->format('Y-m-d')] ?? null;
                                @endphp
                                <td @class(['table-warning' => $giorno->isSameDay(\App\Support\OraItaliana::oggi()) && ! $motivoChiuso, 'table-secondary giorno-chiuso' => $motivoChiuso]) style="min-height: 90px; height: 90px;">
                                    @if ($motivoChiuso)
                                        <div class="small text-muted mb-1" title="{{ $motivoChiuso }}">
                                            <i class="bi bi-lock me-1"></i><strong>Chiuso</strong><br>{{ $motivoChiuso }}
                                        </div>
                                    @endif
                                    @forelse ($delGiorno as $p)
                                        <a href="{{ route('spazi.prenotazioni.index', ['spazio' => $spazioSelezionato->id, 'settimana' => $inizioSettimana->format('Y-m-d'), 'edit' => $p->id]) }}"
                                           class="d-block text-start text-decoration-none mb-1">
                                            <span class="badge bg-primary w-100 text-wrap text-start">
                                                {{ $p->dal->format('H:i') }}–{{ $p->al->format('H:i') }}<br>
                                                {{ \Illuminate\Support\Str::limit($p->titolo, 25) }}
                                            </span>
                                        </a>
                                    @empty
                                        @unless ($motivoChiuso)<span class="text-muted small">&mdash;</span>@endunless
                                    @endforelse
                                </td>
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Lista prossime prenotazioni (tutti gli spazi) --}}
    <div class="card">
        <div class="card-header"><i class="bi bi-list-ul me-1"></i>Prossime prenotazioni</div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Spazio</th><th>Titolo/uso</th><th>Dal</th><th>Al</th><th>Richiedente</th><th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($prossime as $p)
                        <tr>
                            <td><strong>{{ $p->spazio?->nome ?: '-' }}</strong></td>
                            <td>
                                {{ $p->titolo }}
                                @if ($p->socio_id !== null)
                                    <div class="small text-muted">
                                        <span class="badge {{ $p->stato === \App\Models\PrenotazioneSpazio::STATO_CONFERMATA ? 'bg-success' : 'bg-warning' }}">{{ $p->daRimborsare() ? 'Annullata, da rimborsare' : (\App\Models\PrenotazioneSpazio::STATI[$p->stato] ?? $p->stato) }}</span>
                                        @if ((float) $p->importo > 0) € {{ number_format((float) $p->importo, 2, ',', '.') }}{{ $p->quota?->isPagata() ? ', pagata' : ($p->quota ? ', da pagare' : '') }}@endif
                                    </div>
                                @endif
                            </td>
                            <td>{{ $p->dal->format('d/m/Y H:i') }}</td>
                            <td>{{ $p->al->format('d/m/Y H:i') }}</td>
                            <td>
                                @if ($p->socio)
                                    <a href="{{ route('soci.show', $p->socio) }}">{{ $p->socio->nome_completo }}</a>
                                @else
                                    {{ $p->richiedente?->nome ?? '-' }}
                                @endif
                            </td>
                            <td class="text-end">
                                @if ($p->stato === \App\Models\PrenotazioneSpazio::STATO_IN_APPROVAZIONE)
                                    <form method="POST" action="{{ route('spazi.prenotazioni.valuta', $p) }}" class="d-inline">
                                        @csrf @method('PUT')
                                        <button class="btn btn-sm btn-success" name="esito" value="approva">Approva</button>
                                        <button class="btn btn-sm btn-outline-danger" name="esito" value="rifiuta">Rifiuta</button>
                                    </form>
                                @endif
                                @if ($p->daRimborsare())
                                    <form method="POST" action="{{ route('spazi.prenotazioni.rimborsata', $p) }}" class="d-inline" data-conferma="Hai già rimborsato il socio? La prenotazione esce da questo elenco.">
                                        @csrf @method('PUT')
                                        <button class="btn btn-sm btn-outline-success">Rimborso fatto</button>
                                    </form>
                                @endif
                                @php
                                    $pJson = json_encode([
                                        'id' => $p->id,
                                        'spazio_id' => $p->spazio_id,
                                        'titolo' => $p->titolo,
                                        'dal' => $p->dal->format('Y-m-d\TH:i'),
                                        'al' => $p->al->format('Y-m-d\TH:i'),
                                        'note' => $p->note,
                                    ]);
                                @endphp
                                @if (! in_array($p->stato, \App\Models\PrenotazioneSpazio::CHIUSI, true))
                                <button class="btn btn-sm btn-outline-primary btn-edit-prenotazione" type="button"
                                        data-bs-toggle="modal" data-bs-target="#prenotazioneModal"
                                        data-prenotazione="{{ $pJson }}">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                @endif
                                <form method="POST" action="{{ route('spazi.prenotazioni.destroy', $p) }}" class="d-inline"
                                      data-conferma="Eliminare questa prenotazione?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">Nessuna prenotazione in programma.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $prossime->links() }}</div>

    {{-- Modale crea/modifica prenotazione --}}
    <div class="modal fade" id="prenotazioneModal" tabindex="-1" aria-hidden="true" aria-labelledby="prenotazioneModalTitolo">
        <div class="modal-dialog">
            <div class="modal-content">
                {{-- Giorni chiusi dei prossimi 12 mesi per sede (#36): il browser blocca dal/al prima dell'invio --}}
                <form method="POST" action="{{ route('spazi.prenotazioni.store') }}" id="prenotazioneForm"
                      data-giorni-chiusi="{{ json_encode(['perSede' => $chiusurePerSede, 'sedeDiSpazio' => $sedeDiSpazio, 'proposta' => $proposta]) }}">
                    @csrf
                    <input type="hidden" name="_method" id="prenotazione_method" value="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="prenotazioneModalTitolo">Nuova prenotazione</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="prenotazione_spazio_id" class="form-label">Spazio <span class="text-danger">*</span></label>
                            <select class="form-select @error('spazio_id') is-invalid @enderror" id="prenotazione_spazio_id" name="spazio_id" required>
                                @foreach ($spazi as $sp)
                                    <option value="{{ $sp->id }}"
                                        @selected(old('spazio_id', $spazioSelezionato?->id) === $sp->id)>{{ $sp->nome }}</option>
                                @endforeach
                            </select>
                            @error('spazio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="mb-3">
                            <label for="prenotazione_titolo" class="form-label">Titolo / uso <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('titolo') is-invalid @enderror" id="prenotazione_titolo"
                                   name="titolo" value="{{ old('titolo') }}" maxlength="200" required>
                            @error('titolo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="prenotazione_dal" class="form-label">Dal <span class="text-danger">*</span></label>
                                <input type="datetime-local" class="form-control @error('dal') is-invalid @enderror" id="prenotazione_dal"
                                       name="dal" value="{{ old('dal') }}" required>
                                @error('dal')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="prenotazione_al" class="form-label">Al <span class="text-danger">*</span></label>
                                <input type="datetime-local" class="form-control @error('al') is-invalid @enderror" id="prenotazione_al"
                                       name="al" value="{{ old('al') }}" required>
                                @error('al')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="prenotazione_note" class="form-label">Note</label>
                            <textarea class="form-control @error('note') is-invalid @enderror" id="prenotazione_note" name="note" rows="2">{{ old('note') }}</textarea>
                            @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                        <button type="submit" class="btn btn-primary">Salva</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('prenotazioneForm');
        const titolo = document.getElementById('prenotazioneModalTitolo');
        const metodo = document.getElementById('prenotazione_method');
        const azioneBase = "{{ route('spazi.prenotazioni.store') }}";
        const azioneBaseUpd = "{{ url('spazi/prenotazioni') }}";

        // Giorni chiusi (#36): dal/al non validi se l'intervallo tocca un giorno chiuso della sede
        const chiusi = JSON.parse(form.dataset.giorniChiusi || '{}');
        const campoSpazio = document.getElementById('prenotazione_spazio_id');
        const campoDal = document.getElementById('prenotazione_dal');
        const campoAl = document.getElementById('prenotazione_al');

        function giornoChiuso(dal, al) {
            const giorni = (chiusi.perSede || {})[(chiusi.sedeDiSpazio || {})[campoSpazio.value]] || {};
            if (!dal) { return null; }
            const inizio = new Date(dal.slice(0, 10) + 'T00:00');
            const fine = al && al > dal ? new Date(al) : new Date(dal);
            for (let g = inizio; g < fine || g.getTime() === inizio.getTime(); g = new Date(g.getFullYear(), g.getMonth(), g.getDate() + 1)) {
                const chiave = g.getFullYear() + '-' + String(g.getMonth() + 1).padStart(2, '0') + '-' + String(g.getDate()).padStart(2, '0');
                if (giorni[chiave]) {
                    return 'Il ' + chiave.split('-').reverse().join('/') + ' la sede è chiusa (' + giorni[chiave] + ').';
                }
            }
            return null;
        }

        // In modifica, come sul server, il controllo vale solo se spazio o intervallo cambiano
        let originale = null;

        function invariata() {
            return originale !== null
                && originale.spazio_id === campoSpazio.value
                && originale.dal === campoDal.value
                && originale.al === campoAl.value;
        }

        function controllaChiusure() {
            const messaggio = invariata() ? '' : (giornoChiuso(campoDal.value, campoAl.value) || '');
            campoDal.setCustomValidity(messaggio);
            campoAl.setCustomValidity(messaggio);
        }

        [campoSpazio, campoDal, campoAl].forEach(function (campo) {
            campo?.addEventListener('change', controllaChiusure);
            campo?.addEventListener('input', controllaChiusure);
        });

        document.getElementById('btnNuovaPrenotazione')?.addEventListener('click', function () {
            form.action = azioneBase;
            metodo.value = 'POST';
            titolo.textContent = 'Nuova prenotazione';
            form.reset();
            originale = null;
            // Prima fascia aperta e libera dello spazio selezionato
            if (chiusi.proposta) {
                campoDal.value = chiusi.proposta.dal;
                campoAl.value = chiusi.proposta.al;
            }
            controllaChiusure();
        });

        document.querySelectorAll('.btn-edit-prenotazione').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const p = JSON.parse(this.dataset.prenotazione);
                form.action = azioneBaseUpd + '/' + p.id;
                metodo.value = 'PUT';
                titolo.textContent = 'Modifica prenotazione';
                document.getElementById('prenotazione_spazio_id').value = p.spazio_id ?? '';
                document.getElementById('prenotazione_titolo').value = p.titolo ?? '';
                document.getElementById('prenotazione_dal').value = p.dal ?? '';
                document.getElementById('prenotazione_al').value = p.al ?? '';
                document.getElementById('prenotazione_note').value = p.note ?? '';
                // I valori impostati da codice non scatenano change/input
                originale = { spazio_id: campoSpazio.value, dal: campoDal.value, al: campoAl.value };
                controllaChiusure();
            });
        });

        @if ($editPrenotazione)
            @php
                $editPrenotazioneData = [
                    'id' => $editPrenotazione->id,
                    'spazio_id' => $editPrenotazione->spazio_id,
                    'titolo' => $editPrenotazione->titolo,
                    'dal' => $editPrenotazione->dal->format('Y-m-d\TH:i'),
                    'al' => $editPrenotazione->al->format('Y-m-d\TH:i'),
                    'note' => $editPrenotazione->note,
                ];
            @endphp
            (function () {
                const p = @json($editPrenotazioneData);
                form.action = azioneBaseUpd + '/' + p.id;
                metodo.value = 'PUT';
                titolo.textContent = 'Modifica prenotazione';
                document.getElementById('prenotazione_spazio_id').value = p.spazio_id;
                document.getElementById('prenotazione_titolo').value = p.titolo;
                document.getElementById('prenotazione_dal').value = p.dal;
                document.getElementById('prenotazione_al').value = p.al;
                document.getElementById('prenotazione_note').value = p.note ?? '';
                originale = { spazio_id: campoSpazio.value, dal: campoDal.value, al: campoAl.value };
                controllaChiusure();
                new bootstrap.Modal(document.getElementById('prenotazioneModal')).show();
            })();
        @elseif ($errors->any())
            new bootstrap.Modal(document.getElementById('prenotazioneModal')).show();
        @endif
    });
</script>
@endpush
