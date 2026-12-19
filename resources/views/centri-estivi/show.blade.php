@extends('layouts.app')

@section('title', $centro->nome.' - Centri estivi - '.session('app_name', config('app.name')))

@php
    /** @var \App\Models\CentroEstivo $centro */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $puoModificare = auth()->user()->can('update', $centro);
    $puoEliminare = auth()->user()->can('delete', $centro);
    $puoIscrivere = auth()->user()->can('iscrivi', $centro);
    // Modulo respinto dalla validazione: si riapre la sua riga
    $formInErrore = (string) old('_form');
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1">
                <i class="bi bi-sun me-2"></i>{{ $centro->nome }}
                @unless ($centro->attivo)<span class="badge bg-secondary fs-6 align-middle">Non attivo</span>@endunless
            </h1>
            <p class="text-muted mb-0">Anno {{ $centro->anno }} · {{ $centro->periodi->count() }} {{ $centro->periodi->count() === 1 ? 'periodo' : 'periodi' }} · {{ $iscrizioni->filter->isAttiva()->count() }} iscritti</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('centri-estivi.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Centri estivi</a>
            <a href="{{ route('centri-estivi.iscritti', $centro) }}" class="btn btn-outline-secondary"><i class="bi bi-people me-1"></i>Iscritti per periodo</a>
            @if ($puoIscrivere && $centro->periodi->isNotEmpty())
                <a href="{{ route('centri-estivi.iscrizioni.create', $centro) }}" class="btn btn-primary"><i class="bi bi-person-plus me-1"></i>Nuova iscrizione</a>
            @endif
            @if ($puoModificare)
                <a href="{{ route('centri-estivi.edit', $centro) }}" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
            @endif
            @if ($puoEliminare)
                <form method="POST" action="{{ route('centri-estivi.destroy', $centro) }}" data-conferma="Eliminare questo centro estivo?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
                </form>
            @endif
        </div>
    </div>

    @if ($centro->descrizione)
        <p class="mb-3">{!! nl2br(e($centro->descrizione)) !!}</p>
    @endif

    {{-- Periodi --}}
    <div class="card mb-3">
        <div class="card-header bg-white fw-semibold"><i class="bi bi-calendar-week me-1"></i>Periodi</div>
        <div class="card-body">
            @if ($centro->periodi->isEmpty())
                <p class="text-muted mb-3">Nessun periodo: aggiungine almeno uno per aprire le iscrizioni.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th>Periodo</th>
                                <th>Date</th>
                                <th class="text-center">Iscritti / posti</th>
                                <th class="text-end">Prezzo</th>
                                <th class="text-end"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($centro->periodi as $periodo)
                                @php
                                    $iscrittiPeriodo = (int) ($occupati[$periodo->id] ?? 0);
                                    $chiave = 'periodo-'.$periodo->id;
                                @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $periodo->nome }}</td>
                                    <td class="text-nowrap">{{ $periodo->data_inizio->format('d/m/Y') }} – {{ $periodo->data_fine->format('d/m/Y') }}</td>
                                    <td class="text-center">
                                        <a href="{{ route('centri-estivi.iscritti', [$centro, 'periodo' => $periodo->id]) }}">{{ $iscrittiPeriodo }} / {{ $periodo->posti }}</a>
                                        @if ($iscrittiPeriodo >= $periodo->posti)
                                            <span class="badge bg-danger ms-1">Completo</span>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">{{ $euro($periodo->prezzo) }}</td>
                                    <td class="text-end text-nowrap">
                                        @if ($puoModificare)
                                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#{{ $chiave }}" aria-label="Modifica il periodo"><i class="bi bi-pencil"></i></button>
                                        @endif
                                        @if ($puoEliminare && ! isset($usati['periodi'][$periodo->id]))
                                            <form method="POST" action="{{ route('centri-estivi.periodi.destroy', [$centro, $periodo]) }}" class="d-inline" data-conferma="Eliminare il periodo {{ $periodo->nome }}?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina il periodo"><i class="bi bi-trash"></i></button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                                @if ($puoModificare)
                                    <tr class="collapse {{ $formInErrore === $chiave ? 'show' : '' }}" id="{{ $chiave }}">
                                        <td colspan="5" class="bg-light">
                                            <form method="POST" action="{{ route('centri-estivi.periodi.update', [$centro, $periodo]) }}">
                                                @csrf
                                                @method('PUT')
                                                @include('centri-estivi._periodo-campi', ['periodo' => $periodo, 'chiave' => $chiave])
                                                <div class="form-text">Il nuovo prezzo vale per le iscrizioni da qui in avanti: quelle già fatte tengono il loro.</div>
                                                <button type="submit" class="btn btn-primary btn-sm mt-2"><i class="bi bi-save me-1"></i>Salva periodo</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($puoModificare)
                <form method="POST" action="{{ route('centri-estivi.periodi.store', $centro) }}" class="border-top pt-3">
                    @csrf
                    <div class="small fw-semibold mb-2">Aggiungi un periodo</div>
                    @include('centri-estivi._periodo-campi', ['periodo' => null, 'chiave' => 'periodo-nuovo'])
                    <button type="submit" class="btn btn-outline-primary btn-sm mt-2"><i class="bi bi-plus-lg me-1"></i>Aggiungi periodo</button>
                </form>
            @endif
        </div>
    </div>

    {{-- Servizi opzionali --}}
    <div class="card mb-3">
        <div class="card-header bg-white fw-semibold"><i class="bi bi-basket me-1"></i>Servizi opzionali</div>
        <div class="card-body">
            @if ($centro->servizi->isEmpty())
                <p class="text-muted mb-3">Nessun servizio opzionale (pre-scuola, post-scuola, mensa, trasporto…).</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th>Servizio</th>
                                <th class="text-end">Prezzo</th>
                                <th class="text-end"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($centro->servizi as $servizio)
                                @php $chiave = 'servizio-'.$servizio->id; @endphp
                                <tr>
                                    <td>
                                        <span class="fw-semibold">{{ $servizio->nome }}</span>
                                        @if ($servizio->descrizione)<div class="small text-muted">{{ $servizio->descrizione }}</div>@endif
                                    </td>
                                    <td class="text-end text-nowrap">{{ $euro($servizio->prezzo) }} <span class="small text-muted">{{ $servizio->per_periodo ? 'per periodo' : 'una tantum' }}</span></td>
                                    <td class="text-end text-nowrap">
                                        @if ($puoModificare)
                                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#{{ $chiave }}" aria-label="Modifica il servizio"><i class="bi bi-pencil"></i></button>
                                        @endif
                                        @if ($puoEliminare && ! isset($usati['servizi'][$servizio->id]))
                                            <form method="POST" action="{{ route('centri-estivi.servizi.destroy', [$centro, $servizio]) }}" class="d-inline" data-conferma="Eliminare il servizio {{ $servizio->nome }}?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina il servizio"><i class="bi bi-trash"></i></button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                                @if ($puoModificare)
                                    <tr class="collapse {{ $formInErrore === $chiave ? 'show' : '' }}" id="{{ $chiave }}">
                                        <td colspan="3" class="bg-light">
                                            <form method="POST" action="{{ route('centri-estivi.servizi.update', [$centro, $servizio]) }}">
                                                @csrf
                                                @method('PUT')
                                                @include('centri-estivi._servizio-campi', ['servizio' => $servizio, 'chiave' => $chiave])
                                                <div class="form-text">Il nuovo prezzo vale per le iscrizioni da qui in avanti: quelle già fatte tengono il loro.</div>
                                                <button type="submit" class="btn btn-primary btn-sm mt-2"><i class="bi bi-save me-1"></i>Salva servizio</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($puoModificare)
                <form method="POST" action="{{ route('centri-estivi.servizi.store', $centro) }}" class="border-top pt-3">
                    @csrf
                    <div class="small fw-semibold mb-2">Aggiungi un servizio</div>
                    @include('centri-estivi._servizio-campi', ['servizio' => null, 'chiave' => 'servizio-nuovo'])
                    <button type="submit" class="btn btn-outline-primary btn-sm mt-2"><i class="bi bi-plus-lg me-1"></i>Aggiungi servizio</button>
                </form>
            @endif
        </div>
    </div>

    {{-- Iscrizioni --}}
    <div class="card mb-3">
        <div class="card-header bg-white d-flex justify-content-between flex-wrap align-items-center gap-2">
            <span class="fw-semibold"><i class="bi bi-people me-1"></i>Iscrizioni</span>
            <a href="{{ route('centri-estivi.show', [$centro, 'annullate' => $mostraAnnullate ? null : 1]) }}" class="small">
                {{ $mostraAnnullate ? 'Nascondi le annullate' : 'Mostra anche le annullate' }}
            </a>
        </div>
        <div class="card-body">
            @if ($iscrizioni->isEmpty())
                <p class="text-muted mb-0">Nessuna iscrizione.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Socio</th>
                                <th>Periodi</th>
                                <th>Servizi</th>
                                <th class="text-end">Totale</th>
                                <th>Quota</th>
                                <th class="text-end"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($iscrizioni as $iscrizione)
                                <tr class="{{ $iscrizione->isAttiva() ? '' : 'text-muted' }}">
                                    <td>
                                        @if ($iscrizione->socio)
                                            @can('view', $iscrizione->socio)
                                                <a href="{{ route('soci.show', $iscrizione->socio) }}">{{ $iscrizione->socio->cognome }} {{ $iscrizione->socio->nome }}</a>
                                            @else
                                                {{ $iscrizione->socio->cognome }} {{ $iscrizione->socio->nome }}
                                            @endcan
                                        @endif
                                        @unless ($iscrizione->isAttiva())
                                            <span class="badge bg-secondary ms-1">Annullata</span>
                                        @endunless
                                    </td>
                                    <td>{{ $iscrizione->periodi->pluck('nome')->join(', ') }}</td>
                                    <td>{{ $iscrizione->servizi->pluck('nome')->join(', ') ?: '—' }}</td>
                                    <td class="text-end text-nowrap">{{ $euro($iscrizione->totale) }}</td>
                                    <td class="text-nowrap">
                                        @if ($iscrizione->quota)
                                            @php $statoQuota = $iscrizione->quota->statoCalcolato(); @endphp
                                            <span class="badge {{ $statoQuota === \App\Models\Quota::STATO_PAGATA ? 'bg-success' : ($statoQuota === \App\Models\Quota::STATO_SCADUTA ? 'bg-danger' : 'bg-warning text-dark') }}">{{ $statoQuota }}</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        @if ($puoModificare && $iscrizione->isAttiva())
                                            <a href="{{ route('centri-estivi.iscrizioni.edit', [$centro, $iscrizione]) }}" class="btn btn-sm btn-outline-primary" aria-label="Modifica l'iscrizione"><i class="bi bi-pencil"></i></a>
                                            <form method="POST" action="{{ route('centri-estivi.iscrizioni.annulla', [$centro, $iscrizione]) }}" class="d-inline"
                                                  data-conferma="Annullare l'iscrizione? I posti si liberano; una quota non pagata viene eliminata, una quota pagata resta.">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Annulla l'iscrizione"><i class="bi bi-x-circle"></i></button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endsection
