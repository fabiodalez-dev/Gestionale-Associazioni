@extends('pubblico.layouts.app')

@section('title', __('Le mie prenotazioni — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-4">{{ __('Le mie prenotazioni') }}</h1>

    @include('pubblico.account._nav')

    {{-- Filtri per stato --}}
    <div class="d-flex flex-wrap gap-2 mb-3">
        <a href="{{ route('pubblico.account.prenotazioni.index', $associazione->slug) }}"
           class="btn btn-sm {{ $statoFiltro === null ? 'btn-primary' : 'btn-outline-secondary' }}">{{ __('Tutte') }}</a>
        @foreach ([
            \App\Models\Prenotazione::STATO_CONFERMATA => 'Confermate',
            \App\Models\Prenotazione::STATO_IN_APPROVAZIONE => 'In approvazione',
            \App\Models\Prenotazione::STATO_ACCONTO_PAGATO => 'Acconto pagato',
            \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO => 'In attesa di pagamento',
            \App\Models\Prenotazione::STATO_LISTA_ATTESA => 'Lista d\'attesa',
            \App\Models\Prenotazione::STATO_ANNULLATA => 'Annullate',
            \App\Models\Prenotazione::STATO_SCADUTA => 'Scadute',
        ] as $valore => $etichetta)
            <a href="{{ route('pubblico.account.prenotazioni.index', ['associazione' => $associazione->slug, 'stato' => $valore]) }}"
               class="btn btn-sm {{ $statoFiltro === $valore ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $etichetta }}</a>
        @endforeach
    </div>

    @if ($prenotazioni->isEmpty())
        <div class="text-center text-muted py-5">
            <i class="bi bi-ticket-perforated display-5 d-block mb-2"></i>
            {{ $statoFiltro !== null ? __('Nessuna prenotazione con questo stato.') : __('Nessuna prenotazione.') }}
        </div>
    @else
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('Evento') }}</th>
                            <th>{{ __('Data') }}</th>
                            <th>{{ __('Posti') }}</th>
                            <th>{{ __('Codice') }}</th>
                            <th>{{ __('Stato') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($prenotazioni as $prenotazione)
                            <tr>
                                <td class="fw-semibold">{{ $prenotazione->evento?->titolo }} @include('eventi._badge-cambio', ['evento' => $prenotazione->evento])</td>
                                <td class="text-nowrap">{{ $prenotazione->evento?->data_evento?->format('d/m/Y H:i') }}</td>
                                <td>{{ $prenotazione->posti }}</td>
                                <td class="font-monospace">{{ $prenotazione->codice }}</td>
                                <td>
                                    @include('pubblico.account._stato-badge')
                                    @if ($posizioniCoda->has($prenotazione->id))
                                        <span class="small text-muted d-block">{{ __('in coda: :idº', ['id' => $posizioniCoda->get($prenotazione->id)]) }}</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <a href="{{ route('pubblico.account.prenotazioni.show', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                                       class="btn btn-sm btn-outline-secondary">{{ __('Dettaglio') }}</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">
            {{ $prenotazioni->links() }}
        </div>
    @endif

    @if ($ricevutePassate->isNotEmpty() || $quotePassate->isNotEmpty())
        <h2 class="h5 mt-4">{{ __('Ricevute di tutele concluse') }}</h2>
        <p class="text-muted small">{{ __('Prenotazioni e quote che hai pagato per un minore quando ne eri tutore.') }}</p>
        <ul class="list-group">
            @foreach ($ricevutePassate as $passata)
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-semibold">{{ $passata->evento?->titolo ?? __('Evento archiviato') }}</span>
                        <span class="text-muted small d-block">{{ __('Pagata il :data', ['data' => \App\Support\OraItaliana::di($passata->pagata_at ?? $passata->pagamenti->max('pagato_at'))?->format('d/m/Y')]) }}</span>
                    </div>
                    <a class="btn btn-sm btn-outline-secondary"
                       href="{{ route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $associazione->slug, 'prenotazione' => $passata->id]) }}">
                        <i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Ricevuta') }}
                    </a>
                </li>
            @endforeach
            @foreach ($quotePassate as $quota)
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-semibold">{{ $quota->tipo }} {{ $quota->annoScritto() }}</span>
                        <span class="text-muted small d-block">{{ __('Pagata il :data', ['data' => $quota->data_pagamento?->format('d/m/Y')]) }}</span>
                    </div>
                    <a class="btn btn-sm btn-outline-secondary"
                       href="{{ route('pubblico.account.quote.ricevuta', ['associazione' => $associazione->slug, 'quota' => $quota->id]) }}">
                        <i class="bi bi-file-earmark-pdf me-1"></i>{{ __('Ricevuta') }}
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
