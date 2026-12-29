@extends('layouts.app')

@section('title', 'Campagna rinnovi '.$etichettaAnno.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1">Campagna rinnovi {{ $etichettaAnno }}</h1>
            <p class="text-muted mb-0">Soci attivi senza tessera per il {{ $etichettaAnno }}: invia il link di pagamento personale per il rinnovo.</p>
        </div>
        <div class="btn-toolbar gap-2">
            @if (auth()->user()?->can('create', \App\Models\Lettera::class) && auth()->user()->can('create', \App\Models\Tessera::class))
                <a href="{{ route('lettere.index', ['rinnovi' => 1, 'anno' => $anno]) }}" class="btn btn-outline-secondary"><i class="bi bi-envelope-paper me-1"></i>Lettere su carta</a>
            @endif
            <a href="{{ route('tessere.index') }}" class="btn btn-outline-secondary"><i class="bi bi-card-heading me-1"></i>Tessere</a>
        </div>
    </div>

    @if (count($anni) > 1)
        <ul class="nav nav-pills mb-3" aria-label="Anno della campagna">
            @foreach ($anni as $a)
                <li class="nav-item">
                    <a class="nav-link {{ $a === $anno ? 'active' : '' }}" @if ($a === $anno) aria-current="page" @endif href="{{ route('campagna-rinnovi.index', ['anno' => $a]) }}">{{ ucfirst($annoSociale->nome()) }} {{ $annoSociale->etichetta($a) }}</a>
                </li>
            @endforeach
        </ul>
    @endif
    @error('anno')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror

    {{-- Contatori --}}
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small">Da rinnovare</div>
                    <div class="fs-3 fw-semibold" data-testid="contatore-da-rinnovare">{{ $contatori['da_rinnovare'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small">Email inviate</div>
                    <div class="fs-3 fw-semibold text-primary" data-testid="contatore-inviate">{{ $contatori['inviate'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small">Quote pagate</div>
                    <div class="fs-3 fw-semibold text-success" data-testid="contatore-pagate">{{ $contatori['pagate'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted small">Tessere {{ $etichettaAnno }} emesse</div>
                    <div class="fs-3 fw-semibold text-success" data-testid="contatore-rinnovate">{{ $contatori['rinnovate'] }}</div>
                </div>
            </div>
        </div>
    </div>

    @if ($soci->isEmpty())
        <div class="card">
            <div class="card-body text-center text-muted py-5">
                <i class="bi bi-check2-circle display-5 d-block mb-2 opacity-50"></i>
                Tutti i soci attivi hanno già la tessera {{ $etichettaAnno }}. Nessun rinnovo da sollecitare.
            </div>
        </div>
        @if ($inScadenza > 0)
            <div class="alert alert-info mt-3" role="status" data-testid="tessere-in-scadenza">
                {{ $inScadenza === 1 ? 'Un socio ha' : $inScadenza.' soci hanno' }} {{ $anno === $annoSociale->inCorso() ? 'già questa tessera, ma scade' : 'una tessera che scade' }} entro {{ $giorniScadenza === 1 ? 'un giorno' : $giorniScadenza.' giorni' }}.
                @if (auth()->user()?->isSuperAdmin() || auth()->user()?->can('soci.view'))
                    <a class="alert-link" href="{{ \App\Services\Rinnovi\TessereInScadenza::elenco() }}">Vedi chi sono</a>.
                @endif
                @if ($daProlungare > 0)
                    <br>{{ $daProlungare === 1 ? 'Una tessera finisce' : $daProlungare.' tessere finiscono' }} prima {{ $annoSociale->sociale() ? "dell'anno sociale" : 'della stagione' }}: succede se è cambiata la data di inizio. Si portano alla data giusta da <strong>Impostazioni → Tesseramento</strong>.
                @endif
                @if ($emessePrima > 0)
                    <br>{{ $emessePrima === 1 ? 'Una tessera è stata emessa' : $emessePrima.' tessere sono state emesse' }} prima dell'inizio dell'anno sociale {{ $etichettaAnno }}: succede se è cambiata la data di inizio. In <strong>Impostazioni → Tesseramento</strong> si sceglie per che anno valgono.
                @endif
            </div>
        @endif
    @else
        <form method="POST" action="{{ route('campagna-rinnovi.invia') }}" id="campagnaForm">
            @csrf
            <input type="hidden" name="anno" value="{{ $anno }}">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="selezionaTutti">
                        <label class="form-check-label" for="selezionaTutti">Seleziona tutti</label>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-send me-1"></i>Invia email di rinnovo ai selezionati
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 36px;"></th>
                                <th>Socio</th>
                                <th>Email</th>
                                <th>Tipo socio</th>
                                @can('viewAny', \App\Models\Quota::class)<th>Quota {{ $etichettaAnno }}</th>@endcan
                                <th>Stato campagna</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($soci as $socio)
                                @php
                                    $quota = $socio->getAttribute('quota_anno');
                                    $inviata = (bool) $socio->getAttribute('campagna_inviata');
                                    $pagata = (bool) $socio->getAttribute('campagna_pagata');
                                    $contattabile = $socio->riceveEmail();
                                @endphp
                                <tr>
                                    <td>
                                        <input class="form-check-input socio-check" type="checkbox" name="socio_ids[]"
                                               value="{{ $socio->id }}" @disabled(! $contattabile)>
                                    </td>
                                    <td>
                                        <a href="{{ route('soci.show', $socio) }}">{{ $socio->cognome }} {{ $socio->nome }}</a>
                                        <div class="text-muted small">n. {{ $socio->numero_socio }}</div>
                                    </td>
                                    <td>
                                        @if (blank($socio->email))
                                            <span class="text-muted">—</span>
                                        @elseif ($socio->email_opt_out)
                                            {{ $socio->email }} <span class="badge text-bg-secondary">Opt-out</span>
                                        @elseif ($socio->emailNonFunziona())
                                            {{ $socio->email }} <span class="badge text-bg-danger">Non funziona</span>
                                        @else
                                            {{ $socio->email }}
                                        @endif
                                    </td>
                                    <td>{{ $socio->tipoSocio?->nome ?? '—' }}</td>
                                    @can('viewAny', \App\Models\Quota::class)
                                    <td>
                                        @if ($quota !== null)
                                            &euro; {{ number_format((float) $quota->importo, 2, ',', '.') }}
                                            @if ($quota->isPagata())
                                                <span class="badge text-bg-success">Pagata</span>
                                            @else
                                                <span class="badge text-bg-secondary">Da pagare</span>
                                            @endif
                                        @else
                                            <span class="text-muted">Da creare</span>
                                        @endif
                                    </td>
                                    @endcan
                                    <td>
                                        @if ($pagata)
                                            <span class="badge text-bg-success">Pagata</span>
                                        @elseif ($inviata)
                                            <span class="badge text-bg-primary">Inviata</span>
                                        @else
                                            <span class="badge text-bg-light text-dark border">Da inviare</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </form>

        @push('scripts')
            <script @cspNonce>
                document.getElementById('selezionaTutti')?.addEventListener('change', function () {
                    document.querySelectorAll('.socio-check:not(:disabled)')
                        .forEach((cb) => { cb.checked = this.checked; });
                });
            </script>
        @endpush
    @endif
@endsection
