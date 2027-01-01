@extends('layouts.app')

@section('title', 'Prenotazioni - '.$evento->titolo.' - '.session('app_name', config('app.name')))

@php
    use App\Models\Prenotazione;

    $badgeStato = Prenotazione::ETICHETTE;
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-ticket-perforated me-2"></i>Prenotazioni</h1>
            <p class="text-muted mb-0">
                {{ $evento->titolo }} &middot; {{ $evento->data_evento?->format('d/m/Y H:i') }}
                @if ($evento->luogo) &middot; {{ $evento->luogo }} @endif
                @include('eventi._badge-cambio')
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            @include('email._scrivi-iscritti', ['tipo' => 'evento', 'record' => $evento])
            <a href="{{ route('eventi.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Eventi
            </a>
            <a href="{{ route('eventi.prenotazioni.export', array_filter(['evento' => $evento->id, 'stato' => $stato !== 'all' ? $stato : null])) }}"
               class="btn btn-outline-primary">
                <i class="bi bi-download me-1"></i>Esporta CSV
            </a>
            @can('update', $evento)
                @if ($evento->accettaDallaSegreteria() && auth()->user()?->can('viewAny', \App\Models\Socio::class))
                    <a href="{{ route('eventi.prenotazioni.create', $evento) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuova prenotazione</a>
                @endif
                @if ($evento->chiedeDati())
                    <a href="{{ route('eventi.dati-partecipanti.show', $evento) }}" class="btn btn-outline-secondary"><i class="bi bi-person-vcard me-1"></i>Dati dei partecipanti</a>
                @endif
                <a href="{{ route('eventi.cambio.show', $evento) }}" class="btn btn-outline-secondary"><i class="bi bi-calendar-x me-1"></i>Annulla o rinvia</a>
            @endcan
            <form method="POST" action="{{ route('eventi.prenotazioni.promuovi', $evento) }}" class="m-0"
                  data-conferma="Promuovere la lista d'attesa (FIFO, nei limiti della capienza)?">
                @csrf
                <button type="submit" class="btn btn-primary" {{ $conteggi['numero_in_coda'] === 0 ? 'disabled' : '' }}>
                    <i class="bi bi-arrow-up-circle me-1"></i>Promuovi lista d'attesa
                </button>
            </form>
        </div>
    </div>

    {{-- Conteggi in testa: confermate / riservate / coda / capienza --}}
    <div class="metrics-strip mb-4">
        <div class="metric-cell metric-ok">
            <div class="metric-head">
                <span class="metric-chip"><i class="bi bi-check-circle"></i></span>
                <span class="metric-label">Posti confermati</span>
            </div>
            <div class="metric-value">{{ $conteggi['posti_confermati'] }}<span class="metric-hint">{{ $conteggi['numero_confermate'] }} pren.</span></div>
        </div>
        <div class="metric-cell {{ $conteggi['posti_riservati'] > 0 ? 'metric-warn' : '' }}">
            <div class="metric-head">
                <span class="metric-chip"><i class="bi bi-hourglass-split"></i></span>
                <span class="metric-label">Posti riservati</span>
            </div>
            <div class="metric-value">
                {{ $conteggi['posti_riservati'] }}<span class="metric-hint">{{ $conteggi['numero_riservate'] }} pren.</span>
                @if ($conteggi['numero_da_approvare'] > 0)
                    <span class="metric-hint text-primary" title="Prenotazioni in attesa della tua approvazione">{{ $conteggi['numero_da_approvare'] }} da approvare</span>
                @endif
            </div>
        </div>
        <div class="metric-cell">
            <div class="metric-head">
                <span class="metric-chip"><i class="bi bi-people"></i></span>
                <span class="metric-label">In lista d'attesa</span>
            </div>
            <div class="metric-value">{{ $conteggi['posti_in_coda'] }}<span class="metric-hint">{{ $conteggi['numero_in_coda'] }} pren.</span></div>
        </div>
        <div class="metric-cell {{ $conteggi['capienza'] !== null && ($conteggi['posti_confermati'] + $conteggi['posti_riservati']) > $conteggi['capienza'] ? 'metric-warn' : '' }}">
            <div class="metric-head">
                <span class="metric-chip"><i class="bi bi-grid-3x3-gap"></i></span>
                <span class="metric-label">Capienza</span>
            </div>
            <div class="metric-value">
                {{ $conteggi['capienza'] ?? 'Illimitata' }}
                @if ($conteggi['capienza'] !== null && ($conteggi['posti_confermati'] + $conteggi['posti_riservati']) > $conteggi['capienza'])
                    <span class="metric-hint text-danger" title="Più posti occupati della capienza">overbooking</span>
                @endif
            </div>
        </div>
    </div>

    {{-- Filtro stato --}}
    <form method="GET" action="{{ route('eventi.prenotazioni.index', $evento) }}" class="row g-2 mb-3">
        <div class="col-12 col-md-4">
            <div class="input-group">
                <label class="input-group-text" for="stato"><i class="bi bi-funnel"></i></label>
                <select class="form-select" id="stato" name="stato" data-invio-automatico>
                    <option value="all" @selected($stato === 'all')>Tutti gli stati</option>
                    @foreach ($stati as $s)
                        <option value="{{ $s }}" @selected($stato === $s)>{{ $badgeStato[$s][1] ?? ucfirst($s) }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </form>

    {{-- Viste salvate (f.5 piano "Gestione 2" — modulo operativita) --}}
    <div class="mb-3">
        @includeIf('operativita._viste-salvate', ['scope' => 'prenotazioni', 'vsRoute' => 'eventi.prenotazioni.index', 'vsRouteParams' => ['evento' => $evento->id]])
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Codice</th>
                            <th>Chi ha prenotato</th>
                            <th class="text-center">Posti</th>
                            <th>Stato</th>
                            <th>Pagamento</th>
                            <th>Check-in</th>
                            <th class="text-end">Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($prenotazioni as $prenotazione)
                            @php
                                [$badgeClass, $badgeLabel] = $badgeStato[$prenotazione->stato] ?? ['bg-secondary', ucfirst($prenotazione->stato)];
                                $account = $prenotazione->account;
                            @endphp
                            <tr>
                                <td>
                                    <span class="fw-semibold">{{ $prenotazione->codice }}</span>
                                    <div class="text-muted small">{{ \App\Support\OraItaliana::di($prenotazione->created_at)?->format('d/m/Y H:i') }}</div>
                                </td>
                                <td>
                                    @if ($account)
                                        @if ($account->trashed())
                                            <span class="text-muted fst-italic">Account anonimizzato</span>
                                        @else
                                            <a href="{{ route('accounts.show', $account) }}">{{ $account->cognome }} {{ $account->nome }}</a>
                                            <div class="text-muted small">{{ $account->email }}</div>
                                            @if ($prenotazione->socioTutelato)
                                                <div class="small">Per {{ $prenotazione->socioTutelato->nome_completo }}</div>
                                            @endif
                                        @endif
                                    @elseif ($prenotazione->account_id === null && $prenotazione->socioTutelato)
                                        <a href="{{ route('soci.show', $prenotazione->socioTutelato) }}">{{ $prenotazione->socioTutelato->cognome }} {{ $prenotazione->socioTutelato->nome }}</a>
                                        <div class="text-muted small">Senza account, prenotato dalla segreteria</div>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                <td class="text-center">{{ $prenotazione->posti }}@foreach ($prenotazione->righe as $riga)<div class="small text-muted text-nowrap">{{ $riga->quantita }} × {{ $riga->nome }}</div>@endforeach</td>
                                <td>
                                    <span class="badge {{ $badgeClass }}">{{ $badgeLabel }}</span>
                                    @if ($prenotazione->stato === Prenotazione::STATO_ANNULLATA && $prenotazione->motivo_annullamento)
                                        <div class="text-muted small">{{ $prenotazione->motivo_annullamento }}</div>
                                    @elseif ($prenotazione->rinvio_risposta === Prenotazione::RINVIO_CONFERMA)
                                        <div class="text-success small">Ha confermato la nuova data</div>
                                    @elseif ($prenotazione->rinvio_risposta === Prenotazione::RINVIO_ATTESA && $evento->rinviato_at)
                                        <div class="text-muted small">Non ha risposto al rinvio</div>
                                    @endif
                                    @foreach ($prenotazione->rimborsi as $rimborso)
                                        <div class="small {{ $rimborso->stato === \App\Models\RimborsoPrenotazione::DA_FARE ? 'text-danger' : 'text-muted' }}">Rimborso € {{ number_format((float) $rimborso->importo, 2, ',', '.') }}: {{ mb_strtolower(\App\Models\RimborsoPrenotazione::STATI[$rimborso->stato] ?? $rimborso->stato) }}</div>
                                    @endforeach
                                </td>
                                <td>
                                    @if ((float) $prenotazione->importo_totale > 0)
                                        € {{ number_format((float) $prenotazione->importo_totale, 2, ',', '.') }}
                                        @foreach ($prenotazione->pagamenti as $parte)
                                            <div class="small {{ $parte->pagato_at ? 'text-success' : ($parte->inRitardo() ? 'text-danger' : 'text-muted') }}">
                                                {{ ucfirst($parte->tipo) }} € {{ number_format((float) $parte->importo, 2, ',', '.') }}{{ $parte->pagato_at ? ', '.$parte->gateway.' '.\App\Support\OraItaliana::di($parte->pagato_at)?->format('d/m/Y') : ($parte->entro ? ', entro il '.$parte->entro->format('d/m/Y') : '') }}{{ $parte->tipo === 'acconto' && ! $parte->rimborsabile ? ', non rimborsabile' : '' }}
                                                @if ($parte->pagato_at && auth()->user()?->can('viewAny', \App\Models\Quota::class))
                                                    <a href="{{ route('prenotazioni.ricevuta', [$prenotazione->id, 'pagamento' => $parte->id]) }}" class="ms-1" title="Ricevuta numerata"><i class="bi bi-receipt"></i></a>
                                                @endif
                                            </div>
                                        @endforeach
                                        @if ($prenotazione->pagamenti->isNotEmpty() && $prenotazione->stato !== Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
                                            {{-- acconto e saldo dicono già tutto --}}
                                        @elseif ($prenotazione->pagata_at)
                                            <div class="text-success small">
                                                <i class="bi bi-check-circle me-1"></i>{{ ucfirst($prenotazione->gateway ?? 'pagata') }}
                                                {{ \App\Support\OraItaliana::di($prenotazione->pagata_at)?->format('d/m/Y H:i') }}
                                                @if (\Illuminate\Support\Facades\Route::has('prenotazioni.ricevuta') && auth()->user()?->can('viewAny', \App\Models\Quota::class))
                                                    <a href="{{ route('prenotazioni.ricevuta', $prenotazione->id) }}" class="ms-1" title="Ricevuta numerata"><i class="bi bi-receipt"></i></a>
                                                @endif
                                            </div>
                                        @elseif ($prenotazione->stato === Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
                                            <div class="text-warning small">
                                                <i class="bi bi-clock me-1"></i>entro {{ $prenotazione->pagareEntro()?->format('d/m/Y H:i') }}
                                            </div>
                                        @elseif ($prenotazione->stato === Prenotazione::STATO_IN_APPROVAZIONE)
                                            <div class="text-primary small">
                                                <i class="bi bi-hourglass me-1"></i>dopo l'approvazione
                                            </div>
                                        @else
                                            <div class="text-muted small">Non pagata</div>
                                        @endif
                                        @if ($tardivo = $inRitardo->get($prenotazione->codice))
                                            <div class="text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>Arrivati online € {{ number_format((float) $tardivo->importo, 2, ',', '.') }} dopo la scadenza: @can('viewAny', \App\Models\Quota::class)<a href="{{ route('quote.da-verificare') }}">da verificare</a>@else da verificare @endcan</div>
                                        @endif
                                    @else
                                        <span class="text-muted">Gratuita</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($prenotazione->checkin_at)
                                        <span class="text-success"><i class="bi bi-qr-code-scan me-1"></i>{{ \App\Support\OraItaliana::di($prenotazione->checkin_at)?->format('d/m/Y H:i') }}</span>
                                        @if ($prenotazione->postiDaEntrare() > 0)
                                            <div class="text-warning small">{{ $prenotazione->posti_entrati }}/{{ $prenotazione->posti }} posti entrati</div>
                                        @endif
                                        @if ($prenotazione->checkinUtente)
                                            <div class="text-muted small">{{ $prenotazione->checkinUtente->nome_completo }}</div>
                                        @endif
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm" role="group">
                                        @if ($prenotazione->stato === Prenotazione::STATO_IN_APPROVAZIONE)
                                            <form method="POST" action="{{ route('eventi.prenotazioni.approva', [$evento, $prenotazione->id]) }}" class="d-inline"
                                                  data-conferma="Approvare la prenotazione {{ $prenotazione->codice }}?{{ (float) $prenotazione->importo_totale > 0 ? ' L\'utente avrà 30 minuti per pagare.' : '' }}">
                                                @csrf
                                                <button type="submit" class="btn btn-outline-success" title="Approva prenotazione">
                                                    <i class="bi bi-check-lg"></i>
                                                </button>
                                            </form>
                                            <button type="button" class="btn btn-outline-danger btn-rifiuta-prenotazione"
                                                    data-bs-toggle="modal" data-bs-target="#modalRifiutaPrenotazione"
                                                    data-action="{{ route('eventi.prenotazioni.rifiuta', [$evento, $prenotazione->id]) }}"
                                                    data-codice="{{ $prenotazione->codice }}"
                                                    title="Rifiuta prenotazione (motivo obbligatorio)">
                                                <i class="bi bi-x-lg"></i>
                                            </button>
                                        @endif
                                        @if (in_array($prenotazione->stato, [Prenotazione::STATO_IN_ATTESA_PAGAMENTO, Prenotazione::STATO_ACCONTO_PAGATO, Prenotazione::STATO_SCADUTA], true) && $prenotazione->pagata_at === null && (float) $prenotazione->importo_totale > 0)
                                            <form method="POST" action="{{ route('eventi.prenotazioni.conferma-pagamento', [$evento, $prenotazione->id]) }}" class="d-inline"
                                                  data-conferma="{{ $prenotazione->pagamentoDovuto() ? 'Registrare '.($prenotazione->pagamentoDovuto()->tipo === 'acconto' ? "l'acconto" : 'il saldo').' di € '.number_format($prenotazione->importoDovuto(), 2, ',', '.').' per la prenotazione ' : 'Registrare il pagamento offline e confermare la prenotazione ' }}{{ $prenotazione->codice }}?{{ $inRitardo->has($prenotazione->codice) ? ' Attenzione: per questa prenotazione è già arrivato un pagamento online, che è fra i «Pagamenti da verificare». Registra solo un pagamento diverso da quello.' : '' }}">
                                                @csrf
                                                @if ($prenotazione->pagamentoDovuto()) <input type="hidden" name="pagamento" value="{{ $prenotazione->pagamentoDovuto()->id }}"> @endif
                                                <button type="submit" class="btn btn-outline-success" title="Conferma pagamento offline">
                                                    <i class="bi bi-cash-coin"></i>
                                                </button>
                                            </form>
                                        @endif
                                        @if ($prenotazione->stato === Prenotazione::STATO_CONFERMATA)
                                            <form method="POST" action="{{ route('eventi.prenotazioni.reinvia', [$evento, $prenotazione->id]) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-outline-primary" title="Reinvia biglietto via email">
                                                    <i class="bi bi-envelope-arrow-up"></i>
                                                </button>
                                            </form>
                                        @endif
                                        @if ($prenotazione->isAttiva() || $prenotazione->stato === Prenotazione::STATO_LISTA_ATTESA)
                                            <form method="POST" action="{{ route('eventi.prenotazioni.annulla', [$evento, $prenotazione->id]) }}" class="d-inline"
                                                  data-conferma="Annullare la prenotazione {{ $prenotazione->codice }}? I posti liberati promuovono la lista d'attesa.">
                                                @csrf
                                                <button type="submit" class="btn btn-outline-danger" title="Annulla prenotazione">
                                                    <i class="bi bi-x-circle"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">
                                    <i class="bi bi-ticket-perforated d-block mb-2" style="font-size: 2rem;"></i>
                                    @if ($stato !== 'all')
                                        Nessuna prenotazione con questo stato.
                                    @else
                                        Nessuna prenotazione per questo evento.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if ($prenotazioni->hasPages())
            <div class="card-footer bg-white">
                {{ $prenotazioni->links() }}
            </div>
        @endif
    </div>

    {{-- ── Modale: rifiuto prenotazione in approvazione (motivo obbligatorio) ── --}}
    <div class="modal fade" id="modalRifiutaPrenotazione" tabindex="-1" aria-labelledby="modalRifiutaPrenotazioneLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="#" class="modal-content" id="formRifiutaPrenotazione">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="modalRifiutaPrenotazioneLabel">
                        <i class="bi bi-x-circle me-1"></i>Rifiuta prenotazione <span id="rifiutaCodice" class="font-monospace"></span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">
                        La prenotazione viene annullata e i posti liberati promuovono la lista d'attesa.
                        Il motivo viene comunicato al richiedente via email.
                    </p>
                    <div class="mb-2">
                        <label for="motivo_rifiuto_prenotazione" class="form-label">Motivo del rifiuto <span class="text-danger">*</span></label>
                        <textarea class="form-control @error('motivo') is-invalid @enderror" id="motivo_rifiuto_prenotazione"
                                  name="motivo" rows="3" maxlength="500" required>{{ old('motivo') }}</textarea>
                        @error('motivo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-danger"><i class="bi bi-x-lg me-1"></i>Rifiuta</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', function () {
            // La modale di rifiuto è condivisa tra le righe: il bottone imposta action e codice
            document.querySelectorAll('.btn-rifiuta-prenotazione').forEach(function (bottone) {
                bottone.addEventListener('click', function () {
                    document.getElementById('formRifiutaPrenotazione').setAttribute('action', bottone.dataset.action);
                    document.getElementById('rifiutaCodice').textContent = bottone.dataset.codice;
                });
            });
        });
    </script>
@endpush
