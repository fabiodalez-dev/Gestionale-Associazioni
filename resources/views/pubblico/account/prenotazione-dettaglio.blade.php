@extends('pubblico.layouts.app')

@section('title', 'Prenotazione '.$prenotazione->codice.' — '.$associazione->nome)

@section('content')
    @if ($prenotazione->socioTutelato)
        <p>{{ __('Partecipante') }} <strong>{{ $prenotazione->socioTutelato->nome_completo }}</strong></p>
    @endif

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">{{ __('Prenotazione') }} <span class="font-monospace">{{ $prenotazione->codice }}</span></h1>
        <a href="{{ route('pubblico.account.prenotazioni.index', $associazione->slug) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>{{ __('Tutte le prenotazioni') }}
        </a>
    </div>

    @include('pubblico.account._nav')

    @if ($errors->has('annulla'))
        <div class="alert alert-danger" role="alert">{{ $errors->first('annulla') }}</div>
    @endif

    @if ($evento?->isAnnullato())
        <div class="alert alert-danger" role="alert"><strong>{{ __('L\'evento è stato annullato.') }}</strong> {{ $evento->avviso_cambio }}</div>
    @elseif ($urlRinvio !== null)
        <div class="alert alert-warning" role="alert">
            <strong>{{ __('L\'evento ha una nuova data.') }}</strong>
            {{ __('Prima era il :data.', ['data' => $evento->rinviato_dal?->format('d/m/Y H:i')]) }} {{ $evento->avviso_cambio }}
            <a href="{{ $urlRinvio }}" class="btn btn-primary d-block d-sm-inline-block mt-2">{{ __('Conferma o rinuncia') }}</a>
        </div>
    @endif

    @if ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_APPROVAZIONE)
        <div class="alert alert-info" role="alert">
            <i class="bi bi-person-check me-1"></i>
            {{ __('Questa richiesta è') }} <strong>{{ __('in attesa di approvazione') }}</strong> {{ __('da parte dell\'associazione: i tuoi posti sono riservati e riceverai un\'email con l\'esito.') }}
            @if ((float) $prenotazione->importo_totale > 0)
                {{ __('Il pagamento ti sarà richiesto solo dopo l\'approvazione.') }}
            @endif
        </div>
    @elseif (filled($prenotazione->motivo_rifiuto))
        <div class="alert alert-warning" role="alert">
            <i class="bi bi-x-circle me-1"></i>
            {{ __('La richiesta non è stata approvata dall\'associazione.') }}
            <strong>{{ __('Motivo:') }}</strong> {{ $prenotazione->motivo_rifiuto }}
        </div>
    @endif

    <div class="row g-4">
        <div class="col-12 col-lg-7">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-calendar-event me-1"></i>{{ __('Evento') }}</div>
                <div class="card-body">
                    <div class="fw-semibold fs-5">{{ $evento?->titolo }}</div>
                    <div class="text-muted">
                        <i class="bi bi-calendar-event me-1"></i>{{ $evento?->data_evento?->format('d/m/Y H:i') }}
                        @if (filled($evento?->luogo))
                            &middot; <i class="bi bi-geo-alt me-1"></i>{{ $evento->luogo }}
                        @endif
                        @if ($evento?->mappa() !== null)
                            &middot; <a href="{{ $evento->mappa() }}" target="_blank" rel="noopener noreferrer">{{ __('Apri il ritrovo sulla mappa') }}</a>
                        @endif
                    </div>
                    @include('pubblico.eventi._scheda-uscita')

                    <hr>

                    <dl class="row mb-0 small">
                        <dt class="col-5">{{ __('Stato') }}</dt>
                        <dd class="col-7">
                            @include('pubblico.account._stato-badge')
                            @if ($posizioneCoda !== null)
                                <span class="text-muted d-block mt-1">{{ __('Posizione in coda:') }} <strong>{{ $posizioneCoda }}</strong></span>
                            @endif
                        </dd>
                        <dt class="col-5">{{ __('Posti') }}</dt>
                        <dd class="col-7">{{ $prenotazione->posti }}
                            @if ((float) $prenotazione->importo_totale <= 0 && $prenotazione->righe->isNotEmpty()) @include('pubblico.prenotazioni._righe') @endif
                        </dd>
                        @if ($prenotazione->partecipanti->isNotEmpty())
                            <dt class="col-5">{{ __('Partecipanti') }}</dt>
                            <dd class="col-7">{{ $prenotazione->partecipanti->map(fn ($p) => $p->nome.' '.$p->cognome)->implode(', ') }}</dd>
                        @endif
                        @if ($prenotazione->presaVisioneIl() !== null)
                            <dt class="col-5">{{ __('Presa visione') }}</dt>
                            <dd class="col-7">{{ __('Condizioni confermate il :data', ['data' => $prenotazione->presaVisioneIl()]) }}</dd>
                        @endif
                        <dt class="col-5">{{ __('Prenotata il') }}</dt>
                        <dd class="col-7">{{ \App\Support\OraItaliana::di($prenotazione->created_at)?->format('d/m/Y H:i') }}</dd>
                        @if ($prenotazione->checkin_at !== null)
                            <dt class="col-5">{{ __('Check-in') }}</dt>
                            <dd class="col-7">
                                <span class="badge text-bg-success">{{ __('Effettuato') }}</span>
                                {{ \App\Support\OraItaliana::di($prenotazione->checkin_at)?->format('d/m/Y H:i') }}
                            </dd>
                        @endif
                        @if ($prenotazione->annullata_at !== null)
                            <dt class="col-5">{{ __('Annullata il') }}</dt>
                            <dd class="col-7">{{ \App\Support\OraItaliana::di($prenotazione->annullata_at)?->format('d/m/Y H:i') }}
                                @if (filled($prenotazione->motivo_annullamento))
                                    <span class="text-muted d-block">{{ $prenotazione->motivo_annullamento }}</span>
                                @endif
                            </dd>
                        @endif
                    </dl>

                    @if ((float) $prenotazione->importo_totale > 0)
                        <hr>
                        <div class="fw-semibold mb-2"><i class="bi bi-credit-card me-1"></i>{{ __('Pagamento') }}</div>
                        <dl class="row mb-0 small">
                            <dt class="col-5">{{ __('Importo totale') }}</dt>
                            <dd class="col-7">&euro; {{ number_format((float) $prenotazione->importo_totale, 2, ',', '.') }}
                                @if ($prenotazione->righe->isNotEmpty()) @include('pubblico.prenotazioni._righe') @else <span class="text-muted">({{ $prenotazione->posti }} &times; &euro; {{ number_format((float) $prenotazione->prezzo_unitario, 2, ',', '.') }})</span> @endif
                            </dd>
                            @foreach ($prenotazione->pagamenti as $parte)
                                <dt class="col-5">{{ $parte->tipo === 'acconto' ? __('Acconto') : __('Saldo') }}</dt>
                                <dd class="col-7">&euro; {{ number_format((float) $parte->importo, 2, ',', '.') }},
                                    @if ($parte->pagato_at !== null)
                                        {{ __('pagato il :data', ['data' => \App\Support\OraItaliana::di($parte->pagato_at)?->format('d/m/Y')]) }}
                                        <a href="{{ route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id, 'pagamento' => $parte->id]) }}"><i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Ricevuta') }}</a>
                                    @elseif ($parte->entro !== null)
                                        {{ __('da pagare entro il :data', ['data' => $parte->entro->format('d/m/Y')]) }}
                                    @else
                                        {{ __('da pagare') }}
                                    @endif
                                </dd>
                            @endforeach
                            @if ($prenotazione->pagata_at !== null && $prenotazione->pagamenti->isEmpty())
                                <dt class="col-5">{{ __('Pagata il') }}</dt>
                                <dd class="col-7">{{ \App\Support\OraItaliana::di($prenotazione->pagata_at)?->format('d/m/Y H:i') }}</dd>
                                <dt class="col-5">{{ __('Metodo') }}</dt>
                                <dd class="col-7 text-capitalize">{{ $prenotazione->gateway }}</dd>
                                <dt class="col-5">{{ __('Transazione') }}</dt>
                                <dd class="col-7 font-monospace text-break">{{ $prenotazione->gateway_transaction_id }}</dd>
                                @if ((float) $prenotazione->importo_totale > 0 && \Illuminate\Support\Facades\Route::has('pubblico.account.prenotazioni.ricevuta'))
                                    <dt class="col-5">{{ __('Ricevuta') }}</dt>
                                    <dd class="col-7"><a href="{{ route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"><i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Scarica PDF') }}</a></dd>
                                @endif
                            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
                                <dt class="col-5">{{ __('Scadenza pagamento') }}</dt>
                                <dd class="col-7">{{ $prenotazione->pagareEntro()?->format('d/m/Y H:i') }}</dd>
                            @endif
                        </dl>
                        @if (in_array($prenotazione->stato, [\App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO, \App\Models\Prenotazione::STATO_ACCONTO_PAGATO], true))
                            <a href="{{ route('pubblico.prenotazioni.paga', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                               class="btn btn-primary btn-sm mt-3">
                                <i class="bi bi-credit-card me-1"></i>{{ __('Paga ora') }}
                            </a>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-qr-code me-1"></i>{{ __('Biglietto') }}</div>
                <div class="card-body text-center">
                    @if ($qrSvg !== null)
                        {{-- L'SVG di chillerlan ha solo il viewBox: senza width esplicita collassa a 0 --}}
                        <div class="d-inline-block bg-white p-3 rounded border mb-3 qr-wrapper" style="width: 240px;">
                            {!! $qrSvg !!}
                        </div>
                        <p class="text-muted small">{{ __('Mostra questo QR all\'ingresso dell\'evento.') }}</p>
                        <a href="{{ route('pubblico.account.prenotazioni.biglietto', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                           class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Scarica biglietto PDF') }}
                        </a>
                    @else
                        <p class="text-muted py-4 mb-0">
                            <i class="bi bi-qr-code display-6 d-block mb-2 opacity-50"></i>
                            {{ __('Il biglietto con QR sarà disponibile quando la prenotazione sarà confermata.') }}
                        </p>
                    @endif

                    @if ($annullabile)
                        <hr>
                        <form method="POST"
                              action="{{ route('pubblico.account.prenotazioni.annulla', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                              data-conferma="{{ __('Vuoi davvero annullare questa prenotazione? L\'operazione non è reversibile.') }}{{ $prenotazione->pagamenti->contains(fn ($p) => $p->tipo === 'acconto' && $p->pagato_at !== null && ! $p->rimborsabile) ? ' '.__('L\'acconto non è rimborsabile se annulli tu.') : '' }}">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="bi bi-x-circle me-1"></i>{{ __('Annulla prenotazione') }}
                            </button>
                        </form>
                        @if ($prenotazione->stato === \App\Models\Prenotazione::STATO_CONFERMATA && $evento?->data_evento !== null && $urlRinvio === null)
                            <p class="text-muted small mt-2 mb-0">
                                {{ __('Annullabile fino a :annullamento_entro_ore ore prima dell\'evento.', ['annullamento_entro_ore' => (int) $evento->annullamento_entro_ore]) }}
                            </p>
                        @endif
                    @elseif ($annullaSoloTutore)
                        <hr>
                        <p class="text-muted small mb-0">
                            {{ __('Questa prenotazione è stata fatta da un tuo tutore: può annullarla solo un tutore.') }}
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
