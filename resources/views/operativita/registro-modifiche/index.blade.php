@use('App\Settings\RegistroSettings')
@extends('layouts.app')

@section('title', 'Registro modifiche - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-clock-history me-2" aria-hidden="true"></i>Registro modifiche</h1>
            <p class="text-muted mb-0">
                <span class="badge bg-primary">{{ $attivita->total() }}</span>
                {{ $attivita->total() === 1 ? 'attività registrata' : 'attività registrate' }} nelle aree che puoi vedere
            </p>
        </div>
        @if ($attivita->isNotEmpty())
            <a href="{{ route('registro-modifiche.export', array_filter($filtri)) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1" aria-hidden="true"></i>CSV</a>
        @endif
    </div>

    {{-- Filtri: area, tipo, operatore, azione, periodo --}}
    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('registro-modifiche.index') }}" class="row g-2 align-items-end">
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_area">Area</label>
                    <select class="form-select form-select-sm" id="filtro_area" name="area">
                        <option value="">Tutte</option>
                        @foreach (array_keys($aree) as $area)
                            <option value="{{ $area }}" @selected($filtri['area'] === $area)>{{ $area }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_modello">Tipo</label>
                    <select class="form-select form-select-sm" id="filtro_modello" name="modello">
                        <option value="">Tutti</option>
                        @foreach ($aree as $area => $tipi)
                            <optgroup label="{{ $area }}">
                                @foreach ($tipi as $tipo)
                                    <option value="{{ $tipo }}" @selected($filtri['modello'] === $tipo)>{{ $tipo }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_utente">Operatore</label>
                    <select class="form-select form-select-sm" id="filtro_utente" name="utente_id">
                        <option value="">Tutti</option>
                        @foreach ($utentiTenant as $u)
                            <option value="{{ $u->id }}" @selected($filtri['utente_id'] === $u->id)>{{ $u->nome_completo ?: $u->email }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_azione">Azione</label>
                    <select class="form-select form-select-sm" id="filtro_azione" name="azione">
                        <option value="">Tutte</option>
                        @foreach ($azioni as $az => $etichetta)
                            <option value="{{ $az }}" @selected($filtri['azione'] === $az)>{{ $etichetta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_dal">Dal</label>
                    <input type="date" class="form-control form-control-sm" id="filtro_dal" name="dal" value="{{ $filtri['dal'] }}">
                </div>
                <div class="col-6 col-lg-3">
                    <label class="form-label small mb-1" for="filtro_al">Al</label>
                    <input type="date" class="form-control form-control-sm" id="filtro_al" name="al" value="{{ $filtri['al'] }}">
                </div>
                <div class="col-12 col-lg-auto d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filtra</button>
                    <a href="{{ route('registro-modifiche.index') }}" class="btn btn-sm btn-outline-secondary">Azzera</a>
                </div>
            </form>
        </div>
    </div>

    @if ($attivita->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-search me-1" aria-hidden="true"></i>Nessuna modifica registrata con i filtri correnti.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Operatore</th>
                        <th scope="col">Azione</th>
                        <th scope="col">Elemento</th>
                        <th scope="col">Dettaglio</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($attivita as $log)
                        @php($riga = $righe[$log->id])
                        <tr>
                            <td class="text-nowrap small">{{ $riga['data'] }}</td>
                            <td class="small">{{ $riga['operatore'] }}</td>
                            <td><span class="badge bg-{{ $riga['colore'] }}">{{ $riga['azione'] }}</span></td>
                            <td class="small">
                                <span class="fw-semibold">{{ $riga['tipo'] }}</span>
                                @if ($riga['nome'] !== null || $riga['url'] !== null)
                                    <div>
                                        @if ($riga['url'] !== null)
                                            <a href="{{ $riga['url'] }}">{{ $riga['nome'] ?? 'Apri' }}</a>
                                        @else
                                            {{ $riga['nome'] }}
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="small">
                                @if ($riga['riservato'])
                                    <span class="text-muted">Dati riservati: il dettaglio non si mostra</span>
                                @elseif ($riga['testo'] === null && $riga['campi'] === [])
                                    <span class="text-muted">—</span>
                                @else
                                    {{ $riga['testo'] }}
                                    <ul class="list-unstyled mb-0">
                                        @foreach ($riga['campi'] as $campo)
                                            <li>
                                                <span class="text-muted">{{ $campo['campo'] }}:</span>
                                                @if ($campo['prima'] !== null)
                                                    <del class="text-danger">{{ $campo['prima'] }}</del>
                                                @endif
                                                @if ($campo['prima'] !== null && $campo['dopo'] !== null)
                                                    <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                                                @endif
                                                @if ($campo['dopo'] !== null)
                                                    <span class="text-success">{{ $campo['dopo'] }}</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="d-flex justify-content-center mt-3">
            {{ $attivita->links() }}
        </div>
    @endif

    @can('manageSettings', $associazione)
        @php($giorni = $associazione->impostazioni(RegistroSettings::class)->giorni)
        <section class="card mt-4" aria-labelledby="durata-registro">
            <div class="card-body">
                <h2 class="h5" id="durata-registro">Per quanto tempo si conservano le attività</h2>
                <p class="text-muted small">Quelle più vecchie si cancellano ogni notte e non si recuperano. Da {{ RegistroSettings::MINIMO }} a {{ RegistroSettings::MASSIMO }} giorni (10 anni); all'inizio sono {{ RegistroSettings::PREDEFINITI }}.</p>
                @if (session('riduzione_registro'))
                    @php($riduzione = session('riduzione_registro'))
                    <div class="alert alert-warning" role="alert">
                        <p>Con {{ $riduzione['giorni'] }} giorni invece di {{ $giorni }} {{ $riduzione['attivita'] === 1 ? 'si cancella 1 attività' : 'si cancellano '.number_format($riduzione['attivita'], 0, ',', '.').' attività' }}. Se ti servono, scarica prima il CSV.</p>
                        <form method="POST" action="{{ route('registro-modifiche.conservazione') }}" class="d-flex flex-wrap gap-2">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="giorni" value="{{ $riduzione['giorni'] }}">
                            <input type="hidden" name="conferma" value="{{ $riduzione['giorni'] }}">
                            <button type="submit" class="btn btn-danger">Riduci e cancella</button>
                            <a href="{{ route('registro-modifiche.index') }}" class="btn btn-outline-secondary">Lascia {{ $giorni }} giorni</a>
                        </form>
                    </div>
                @else
                    <form method="POST" action="{{ route('registro-modifiche.conservazione') }}" class="row g-2 align-items-end">
                        @csrf
                        @method('PUT')
                        <div class="col-auto">
                            <label class="form-label" for="giorni">Giorni</label>
                            <input type="number" class="form-control @error('giorni') is-invalid @enderror" id="giorni" name="giorni" required
                                   min="{{ RegistroSettings::MINIMO }}" max="{{ RegistroSettings::MASSIMO }}" value="{{ old('giorni', $giorni) }}" @error('giorni') aria-describedby="giorni-errore" @enderror>
                            @error('giorni')<div class="invalid-feedback" id="giorni-errore">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-auto"><button type="submit" class="btn btn-primary">Salva</button></div>
                    </form>
                @endif
            </div>
        </section>
    @endcan
@endsection
