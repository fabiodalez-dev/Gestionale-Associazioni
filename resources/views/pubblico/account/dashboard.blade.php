@extends('pubblico.layouts.app')

@section('title', __('Area riservata — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-1">{{ __('Ciao, :nome!', ['nome' => $account->nome]) }}</h1>
    <p class="text-muted mb-4">{{ __('La tua area riservata di :nome.', ['nome' => $associazione->nome]) }}</p>

    @include('pubblico.account._nav')
    @include('membri._avviso-testi')

    <div class="row g-4">
        <div class="col-12 col-lg-8">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold"><i class="bi bi-calendar-event me-1"></i>{{ __('Prossime prenotazioni') }}</span>
                    <a href="{{ route('pubblico.account.prenotazioni.index', $associazione->slug) }}" class="small">{{ __('Vedi tutte') }}</a>
                </div>
                <div class="card-body">
                    @if ($prossime->isEmpty())
                        <div class="text-center text-muted py-4">
                            <i class="bi bi-calendar-x display-6 d-block mb-2"></i>
                            {{ __('Nessuna prenotazione in programma.') }}
                            <div class="mt-2">
                                <a href="{{ route('pubblico.eventi.index', $associazione->slug) }}" class="btn btn-sm btn-primary">
                                    {{ __('Scopri gli eventi') }}
                                </a>
                            </div>
                        </div>
                    @else
                        <div class="list-group list-group-flush">
                            @foreach ($prossime as $prenotazione)
                                <div class="list-group-item d-flex align-items-center gap-3 px-0">
                                    @if ($qrRapidi->has($prenotazione->id))
                                        {{-- QR rapido del biglietto (solo confermate) --}}
                                        <img src="{{ $qrRapidi->get($prenotazione->id) }}" alt="{{ __('QR biglietto :codice', ['codice' => $prenotazione->codice]) }}"
                                             width="72" height="72" class="rounded border flex-shrink-0">
                                    @endif
                                    <div class="flex-grow-1">
                                        <div class="fw-semibold">{{ $prenotazione->evento?->titolo }} @include('eventi._badge-cambio', ['evento' => $prenotazione->evento])</div>
                                        <div class="small text-muted">
                                            {{ $prenotazione->evento?->data_evento?->format('d/m/Y H:i') }}
                                            &middot; {{ $prenotazione->posti }} {{ $prenotazione->posti === 1 ? __('posto') : __('posti') }}
                                            &middot; <span class="font-monospace">{{ $prenotazione->codice }}</span>
                                        </div>
                                        <div class="mt-1">@include('pubblico.account._stato-badge')</div>
                                    </div>
                                    <a href="{{ route('pubblico.account.prenotazioni.show', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                                       class="btn btn-sm btn-outline-secondary flex-shrink-0">{{ __('Dettaglio') }}</a>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-4">
            <div class="card">
                <div class="card-header fw-semibold"><i class="bi bi-person-heart me-1"></i>{{ __('Socio') }}</div>
                <div class="card-body">
                    @if ($account->socio_id !== null)
                        <p class="mb-2"><span class="badge text-bg-success">{{ __('Sei socio') }}</span></p>
                        <p class="text-muted small mb-2">{{ __('Il tuo account è collegato alla tua scheda socio.') }}</p>
                        <a href="{{ route('pubblico.account.tessera', $associazione->slug) }}" class="btn btn-sm btn-primary">
                            {{ __('Tessera & quote') }}
                        </a>
                    @elseif ($richiestaIscrizione !== null && $richiestaIscrizione->isInAttesa())
                        <p class="mb-2"><span class="badge text-bg-info">{{ __('Richiesta in attesa') }}</span></p>
                        <p class="text-muted small mb-2">
                            {{ __('Hai inviato la richiesta di iscrizione il :data: l\'associazione la sta valutando.', ['data' => \App\Support\OraItaliana::di($richiestaIscrizione->created_at)?->format('d/m/Y')]) }}
                        </p>
                        <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-sm btn-outline-secondary">
                            {{ __('Stato della richiesta') }}
                        </a>
                    @elseif ($richiestaIscrizione !== null && $richiestaIscrizione->isUnita())
                        <p class="mb-2"><span class="badge text-bg-info">{{ __('La tua scheda esiste già') }}</span></p>
                        <p class="text-muted small mb-0">{{ __('L\'associazione ha già la tua scheda: chiedile di collegarla a questo account, senza inviare una nuova richiesta.') }}</p>
                    @elseif ($richiestaIscrizione !== null && $richiestaIscrizione->isRifiutata())
                        <p class="mb-2"><span class="badge text-bg-danger">{{ __('Richiesta rifiutata') }}</span></p>
                        @if ($richiestaIscrizione->motivo_rifiuto)
                            <p class="text-muted small mb-2">{{ __('Motivo: :motivo_rifiuto', ['motivo_rifiuto' => $richiestaIscrizione->motivo_rifiuto]) }}</p>
                        @endif
                        <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-sm btn-primary">
                            {{ __('Invia una nuova richiesta') }}
                        </a>
                    @elseif ($richiestaIscrizione !== null && $richiestaIscrizione->isApprovata())
                        <p class="mb-2"><span class="badge text-bg-success">{{ __('Richiesta approvata') }}</span></p>
                        <p class="text-muted small mb-0">
                            {{ __('La tua iscrizione è stata approvata: l\'associazione sta completando il collegamento della tua scheda socio.') }}
                        </p>
                    @elseif ($account->richiesta_socio_at !== null)
                        <p class="mb-2"><span class="badge text-bg-info">{{ __('Richiesta inviata') }}</span></p>
                        <p class="text-muted small mb-0">
                            {{ __('Hai chiesto di diventare socio il :data: l\'associazione ti contatterà.', ['data' => \App\Support\OraItaliana::di($account->richiesta_socio_at)?->format('d/m/Y')]) }}
                        </p>
                    @else
                        <p class="text-muted small mb-2">{{ __('Vuoi far parte di :nome?', ['nome' => $associazione->nome]) }}</p>
                        <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-sm btn-primary">
                            {{ __('Diventa socio') }}
                        </a>
                    @endif
                </div>
            </div>
        </div>

        {{-- Porta un amico (f.23 piano "Organizzazione 3" — modulo relazioni),
             mostrato solo se l'account è collegato a un socio --}}
        @includeIf('relazioni.area-soci._referral-card')
    </div>
@endsection
