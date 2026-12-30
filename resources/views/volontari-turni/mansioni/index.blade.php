@extends('layouts.app')

@section('title', 'Mansioni - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-tools me-2"></i>Mansioni</h1>
            <p class="text-muted mb-0">Competenze e ruoli del volontariato assegnabili ai soci.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @can('viewAny', \App\Models\CandidaturaVolontario::class)
                <a href="{{ route('volontari.candidature.index') }}" class="btn btn-outline-secondary"><i class="bi bi-person-plus me-1"></i>Candidature</a>
            @endcan
            <a href="{{ route('turni.index') }}" class="btn btn-outline-secondary"><i class="bi bi-person-raised-hand me-1"></i>Turni</a>
        </div>
    </div>

    @if ($mansioni->contains('pubblica', true) && $paginaSito !== null)
        <p>Le posizioni sul sito si vedono in <a href="{{ $paginaSito }}" target="_blank" rel="noopener">Diventa volontario</a>.</p>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <form method="POST" action="{{ route('mansioni.store') }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-4">
                    <label class="form-label small mb-1" for="nome">Nome mansione</label>
                    <input type="text" class="form-control @error('nome') is-invalid @enderror" id="nome" name="nome"
                           value="{{ old('nome') }}" maxlength="100" required>
                    @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label small mb-1" for="descrizione">Descrizione</label>
                    <input type="text" class="form-control" id="descrizione" name="descrizione"
                           value="{{ old('descrizione') }}" maxlength="1000">
                </div>
                <div class="col-md-2 text-end">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-plus-lg me-1"></i>Aggiungi</button>
                </div>
            </form>
        </div>
    </div>

    @if ($mansioni->isEmpty())
        <div class="alert alert-light border text-center my-4">
            <i class="bi bi-info-circle me-1"></i>Nessuna mansione ancora creata.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle bg-white">
                <thead>
                    <tr>
                        <th>Mansione</th>
                        <th>Descrizione</th>
                        <th class="text-center">Soci</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($mansioni as $mansione)
                        <tr>
                            <td class="fw-semibold">{{ $mansione->nome }}@if ($mansione->pubblica) <span class="badge bg-success">Sul sito</span>@endif</td>
                            <td class="text-muted">{{ $mansione->descrizione ?: '—' }}</td>
                            <td class="text-center"><span class="badge bg-secondary">{{ $mansione->soci_count }}</span></td>
                            <td class="text-end text-nowrap">
                                @can('update', $mansione)
                                @if ($telegram && \App\Services\Comunicazione\CanaleTelegram::pubblicabile($mansione))
                                    <a href="{{ route('mansioni.telegram.show', $mansione) }}" class="btn btn-sm btn-outline-primary" title="Invia sul canale Telegram{{ $mansione->telegram_inviato_at ? ' (già inviata)' : '' }}"><i class="bi bi-telegram"></i></a>
                                @endif
                                <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse"
                                        data-bs-target="#edit-{{ $mansione->id }}" title="Modifica"><i class="bi bi-pencil"></i></button>
                                <form method="POST" action="{{ route('mansioni.destroy', $mansione) }}" class="d-inline"
                                      data-conferma="Eliminare questa mansione?">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i></button>
                                </form>
                                @endcan
                            </td>
                        </tr>
                        @can('update', $mansione)
                        <tr class="collapse" id="edit-{{ $mansione->id }}">
                            <td colspan="4" class="bg-light">
                                <form method="POST" action="{{ route('mansioni.update', $mansione) }}" class="row g-2 align-items-end">
                                    @csrf @method('PUT')
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1">Nome</label>
                                        <input type="text" class="form-control form-control-sm" name="nome" value="{{ $mansione->nome }}" maxlength="100" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small mb-1">Descrizione</label>
                                        <input type="text" class="form-control form-control-sm" name="descrizione" value="{{ $mansione->descrizione }}" maxlength="1000">
                                    </div>
                                    <div class="col-md-2 text-end">
                                        <button type="submit" class="btn btn-sm btn-primary w-100">Salva</button>
                                    </div>
                                </form>
                                    <form method="POST" action="{{ route('mansioni.sito', $mansione) }}" class="row g-2 mt-3 pt-3 border-top">
                                        @csrf @method('PUT')
                                        <div class="col-12">
                                            <div class="form-check">
                                                <input type="checkbox" class="form-check-input" id="pubblica-{{ $mansione->id }}" name="pubblica" value="1" @checked($mansione->pubblica) aria-describedby="aiuto-{{ $mansione->id }}">
                                                <label class="form-check-label" for="pubblica-{{ $mansione->id }}">Mostrala sul sito come posizione aperta</label>
                                            </div>
                                            <div class="form-text" id="aiuto-{{ $mansione->id }}">Tutti vedono nome, descrizione e i campi qui sotto, e possono candidarsi.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small mb-1" for="impegno-{{ $mansione->id }}">Impegno</label>
                                            <input type="text" class="form-control" id="impegno-{{ $mansione->id }}" name="impegno" value="{{ $mansione->impegno }}" maxlength="200" placeholder="Due ore a settimana">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small mb-1" for="sede-{{ $mansione->id }}">Dove</label>
                                            <select class="form-select" id="sede-{{ $mansione->id }}" name="sede_id" @required($soloAlcuneSedi)>
                                                @unless ($soloAlcuneSedi)<option value="">Non indicato</option>@endunless
                                                @foreach ($sedi as $sede)
                                                    <option value="{{ $sede->id }}" @selected($mansione->sede_id === $sede->id)>{{ $sede->nome }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label small mb-1" for="serve-{{ $mansione->id }}">Che cosa serve</label>
                                            <textarea class="form-control" id="serve-{{ $mansione->id }}" name="cosa_serve" rows="2" maxlength="500" placeholder="Patente B, voglia di stare con i bambini">{{ $mansione->cosa_serve }}</textarea>
                                        </div>
                                        <div class="col-12"><button type="submit" class="btn btn-primary">Salva la posizione</button></div>
                                    </form>
                            </td>
                        </tr>
                        @endcan
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
