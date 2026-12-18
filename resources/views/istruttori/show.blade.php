@extends('layouts.app')

@section('title', $istruttore->nome_completo.' - Istruttori - '.session('app_name', config('app.name')))

@php
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $oreFmt = fn ($valore) => rtrim(rtrim(number_format((float) $valore, 2, ',', '.'), '0'), ',');
    $puoRegistrare = auth()->user()->can('registraOre', $istruttore);
    $puoEliminareOre = auth()->user()->can('eliminaOre', $istruttore);
    // Modulo del registro respinto dalla validazione (campo nascosto _riga, che
    // torna fra i valori inviati solo dopo un rifiuto): si riapre con quei valori
    $rigaInErrore = old('_riga');
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1">
                <i class="bi bi-person-video3 me-2"></i>{{ $istruttore->nome_completo }}
                @unless ($istruttore->attivo)<span class="badge bg-secondary fs-6 align-middle">Non attivo</span>@endunless
            </h1>
            <p class="text-muted mb-0">
                {{ collect([$istruttore->qualifica, $istruttore->disciplina])->filter()->join(' · ') ?: 'Istruttore' }}
                · tariffa {{ $euro($istruttore->tariffa_oraria) }}/h
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('istruttori.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Istruttori</a>
            @can('update', $istruttore)
                <a href="{{ route('istruttori.edit', $istruttore) }}" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
            @endcan
            @can('delete', $istruttore)
                <form method="POST" action="{{ route('istruttori.destroy', $istruttore) }}" data-conferma="Eliminare questo istruttore?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Elimina</button>
                </form>
            @endcan
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card mb-3">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-person-lines-fill me-1"></i>Dati</div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-5">Socio</dt>
                        <dd class="col-7">
                            @if ($istruttore->socio)
                                @can('view', $istruttore->socio)
                                    <a href="{{ route('soci.show', $istruttore->socio) }}">{{ $istruttore->socio->nome_completo }}</a>
                                @else
                                    {{ $istruttore->socio->nome_completo }}
                                @endcan
                            @else
                                —
                            @endif
                        </dd>
                        <dt class="col-5">Codice fiscale</dt>
                        <dd class="col-7">{{ $istruttore->codice_fiscale ?? '—' }}</dd>
                        <dt class="col-5">Tariffa oraria</dt>
                        <dd class="col-7">{{ $euro($istruttore->tariffa_oraria) }}</dd>
                        @if ($istruttore->note)
                            <dt class="col-12">Note</dt>
                            <dd class="col-12 mb-0">{!! nl2br(e($istruttore->note)) !!}</dd>
                        @endif
                    </dl>
                </div>
            </div>

            @if ($puoRegistrare)
                <div class="card mb-3">
                    <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle me-1"></i>Registra ore</div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('istruttori.ore.store', $istruttore) }}">
                            @csrf
                            <input type="hidden" name="_riga" value="nuova">
                            @include('istruttori._riga-ore', ['riga' => null, 'prefisso' => 'nuova', 'rigaInErrore' => $rigaInErrore])
                            <button type="submit" class="btn btn-primary btn-sm w-100 mt-2"><i class="bi bi-save me-1"></i>Registra ore</button>
                        </form>
                    </div>
                </div>
            @endif
        </div>

        <div class="col-md-8">
            <div class="card">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-clock-history me-1"></i>Registro ore {{ $anno }}</span>
                    <form method="GET" action="{{ route('istruttori.show', $istruttore) }}" class="d-flex align-items-center gap-2">
                        <input type="number" class="form-control form-control-sm" style="width:6rem" name="anno" value="{{ $anno }}"
                               min="{{ \App\Http\Requests\Istruttori\OreIstruttoreRequest::PRIMO_ANNO }}" max="{{ \App\Http\Requests\Istruttori\OreIstruttoreRequest::ultimoAnno() }}" aria-label="Anno" data-invio-automatico>
                        <span class="badge bg-success">{{ $oreFmt($totaleOre) }} h</span>
                        <span class="badge bg-primary">{{ $euro($totaleCompenso) }}</span>
                    </form>
                </div>
                <div class="card-body p-0">
                    @if ($ore->isEmpty())
                        <p class="text-muted text-center my-4">Nessuna ora registrata nel {{ $anno }}.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th>Attività</th>
                                        <th class="text-end">Ore</th>
                                        <th class="text-end">Tariffa</th>
                                        <th class="text-end">Compenso</th>
                                        @if ($puoRegistrare)<th></th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($ore as $riga)
                                        <tr>
                                            <td class="text-nowrap">{{ $riga->data->format('d/m/Y') }}</td>
                                            <td>
                                                {{ $riga->descrizione ?? '' }}
                                                @if ($riga->evento)
                                                    <div class="small text-muted"><i class="bi bi-calendar-event me-1"></i>{{ $riga->evento->titolo }}</div>
                                                @endif
                                            </td>
                                            <td class="text-end">{{ $oreFmt($riga->ore) }}</td>
                                            <td class="text-end text-nowrap">{{ $euro($riga->tariffa_oraria) }}</td>
                                            <td class="text-end text-nowrap fw-semibold">{{ $euro($riga->compenso) }}</td>
                                            @if ($puoRegistrare)
                                                <td class="text-end text-nowrap">
                                                    <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse"
                                                            data-bs-target="#modificaOre-{{ $riga->id }}" aria-expanded="{{ $rigaInErrore === $riga->id ? 'true' : 'false' }}" title="Modifica">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                    @if ($puoEliminareOre)
                                                        <form method="POST" action="{{ route('istruttori.ore.destroy', [$istruttore, $riga]) }}" class="d-inline"
                                                              data-conferma="Eliminare questa riga del registro?">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i></button>
                                                        </form>
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                        @if ($puoRegistrare)
                                            <tr class="collapse @if ($rigaInErrore === $riga->id) show @endif" id="modificaOre-{{ $riga->id }}">
                                                <td colspan="6" class="bg-body-tertiary">
                                                    <form method="POST" action="{{ route('istruttori.ore.update', [$istruttore, $riga]) }}">
                                                        @csrf
                                                        @method('PUT')
                                                        <input type="hidden" name="_riga" value="{{ $riga->id }}">
                                                        @include('istruttori._riga-ore', ['riga' => $riga, 'prefisso' => $riga->id, 'rigaInErrore' => $rigaInErrore])
                                                        <div class="text-end mt-2">
                                                            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-check-lg me-1"></i>Salva</button>
                                                        </div>
                                                    </form>
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
