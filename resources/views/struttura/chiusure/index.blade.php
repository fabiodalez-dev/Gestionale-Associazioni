@extends('layouts.app')

@section('title', 'Calendario chiusure - '.session('app_name', config('app.name')))

@section('content')
    @php
        $puoGestire = auth()->user()?->can('create', \App\Models\Chiusura::class) ?? false;
    @endphp
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-calendar-x me-2"></i>Calendario chiusure</h1>
            <p class="text-muted mb-0">Giorni in cui {{ session('associazione_nome', 'l\'associazione') }} o una sua sede è chiusa</p>
        </div>
        @if ($puoGestire)
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#chiusuraModal" id="btnNuovaChiusura">
                <i class="bi bi-plus-lg me-1"></i>Nuova chiusura
            </button>
        @endif
    </div>

    <p class="text-muted small">
        Le scadenze, le prenotazioni degli spazi e le restituzioni delle attrezzature non cadono nei giorni di chiusura.
        Le festività nazionali sono già comprese e non vanno inserite.
    </p>

    <div class="row g-4">
        <div class="col-12 col-xl-8">
            <div class="card">
                <div class="card-header"><i class="bi bi-calendar-x me-2"></i>Chiusure</div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Motivo</th>
                                <th>Periodo</th>
                                <th>Sede</th>
                                @if ($puoGestire)<th class="text-end">Azioni</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($chiusure as $chiusura)
                                <tr @class(['text-muted' => $chiusura->sospesa])>
                                    <td>
                                        {{ $chiusura->descrizione }}
                                        @if ($chiusura->sospesa)<span class="badge bg-secondary ms-1">Sospesa</span>@endif
                                        @if ($chiusura->annuale)<span class="badge bg-info-subtle text-info-emphasis ms-1">Ogni anno</span>@endif
                                    </td>
                                    <td class="text-nowrap">
                                        @php $formato = $chiusura->annuale ? 'j F' : 'd/m/Y'; @endphp
                                        {{ $chiusura->dal->translatedFormat($formato) }}@if (! $chiusura->dal->isSameDay($chiusura->al)) → {{ $chiusura->al->translatedFormat($formato) }}@endif
                                    </td>
                                    <td>{{ $chiusura->sede?->nome ?? 'Tutte le sedi' }}</td>
                                    @if ($puoGestire)
                                        <td class="text-end text-nowrap">
                                            @can('update', $chiusura)
                                                @php
                                                    $chiusuraJson = json_encode([
                                                        'id' => $chiusura->id,
                                                        'descrizione' => $chiusura->descrizione,
                                                        'dal' => $chiusura->dal->toDateString(),
                                                        'al' => $chiusura->al->toDateString(),
                                                        'sede_id' => $chiusura->sede_id,
                                                        'annuale' => $chiusura->annuale,
                                                    ]);
                                                @endphp
                                                <button class="btn btn-sm btn-outline-primary btn-edit-chiusura" type="button"
                                                        data-bs-toggle="modal" data-bs-target="#chiusuraModal"
                                                        data-chiusura="{{ $chiusuraJson }}" aria-label="Modifica">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <form method="POST" action="{{ route('chiusure.sospendi', $chiusura) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $chiusura->sospesa ? 'Riattiva' : 'Sospendi' }}</button>
                                                </form>
                                                <form method="POST" action="{{ route('chiusure.destroy', $chiusura) }}" class="d-inline"
                                                      data-conferma="Eliminare questa chiusura?">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina"><i class="bi bi-trash"></i></button>
                                                </form>
                                            @endcan
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-4">Nessuna chiusura inserita: sono chiuse solo le festività nazionali.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-4">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-flag me-2"></i>Festività nazionali {{ $anno }}</span>
                    <span class="btn-group btn-group-sm">
                        <a class="btn btn-outline-secondary" href="{{ route('chiusure.index', ['anno' => $anno - 1]) }}" aria-label="Anno precedente"><i class="bi bi-chevron-left"></i></a>
                        <a class="btn btn-outline-secondary" href="{{ route('chiusure.index', ['anno' => $anno + 1]) }}" aria-label="Anno successivo"><i class="bi bi-chevron-right"></i></a>
                    </span>
                </div>
                <ul class="list-group list-group-flush">
                    @foreach ($festivita as $data => $nome)
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span>{{ $nome }}</span>
                            <span class="text-muted text-nowrap">{{ \Illuminate\Support\Carbon::parse($data)->translatedFormat('D j M') }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>

    @if ($puoGestire)
        {{-- Modale crea/modifica chiusura --}}
        <div class="modal fade" id="chiusuraModal" tabindex="-1" aria-hidden="true" aria-labelledby="chiusuraModalTitolo">
            <div class="modal-dialog">
                <div class="modal-content">
                    @php
                        // Dopo un errore di validazione il form torna sulla chiusura che si stava modificando
                        $idModifica = old('chiusura_id', $editChiusura?->id);
                    @endphp
                    <form method="POST" action="{{ $idModifica ? route('chiusure.update', $idModifica) : route('chiusure.store') }}" id="chiusuraForm">
                        @csrf
                        <input type="hidden" name="_method" id="chiusura_method" value="{{ $idModifica ? 'PUT' : 'POST' }}">
                        <input type="hidden" name="chiusura_id" id="chiusura_id" value="{{ $idModifica }}">
                        <div class="modal-header">
                            <h5 class="modal-title" id="chiusuraModalTitolo">{{ $idModifica ? 'Modifica chiusura' : 'Nuova chiusura' }}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="chiusura_descrizione" class="form-label">Motivo <span class="text-danger">*</span></label>
                                <input type="text" class="form-control @error('descrizione') is-invalid @enderror" id="chiusura_descrizione" name="descrizione"
                                       value="{{ old('descrizione', $editChiusura?->descrizione) }}" maxlength="150" required placeholder="Es. Ferie estive, Festa del patrono">
                                @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="row">
                                <div class="col-6 mb-3">
                                    <label for="chiusura_dal" class="form-label">Dal <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control @error('dal') is-invalid @enderror" id="chiusura_dal" name="dal"
                                           value="{{ old('dal', $editChiusura?->dal?->toDateString()) }}" required>
                                    @error('dal')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="chiusura_al" class="form-label">Al</label>
                                    <input type="date" class="form-control @error('al') is-invalid @enderror" id="chiusura_al" name="al"
                                           value="{{ old('al', $editChiusura?->al?->toDateString()) }}">
                                    <div class="form-text">Vuoto = un giorno solo.</div>
                                    @error('al')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="chiusura_sede_id" class="form-label">Sede</label>
                                <select class="form-select @error('sede_id') is-invalid @enderror" id="chiusura_sede_id" name="sede_id">
                                    <option value="">Tutte le sedi</option>
                                    @foreach ($sedi as $sede)
                                        <option value="{{ $sede->id }}" @selected(old('sede_id', $editChiusura?->sede_id) === $sede->id)>{{ $sede->nome }}</option>
                                    @endforeach
                                </select>
                                @error('sede_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="chiusura_annuale" name="annuale" value="1"
                                       @checked(old('annuale', $editChiusura?->annuale))>
                                <label class="form-check-label" for="chiusura_annuale">Si ripete ogni anno negli stessi giorni</label>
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
    @endif
@endsection

@if ($puoGestire)
@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('chiusuraForm');
        const titolo = document.getElementById('chiusuraModalTitolo');
        const metodo = document.getElementById('chiusura_method');
        const azioneBase = "{{ route('chiusure.store') }}";

        document.getElementById('btnNuovaChiusura')?.addEventListener('click', function () {
            form.action = azioneBase;
            metodo.value = 'POST';
            titolo.textContent = 'Nuova chiusura';
            form.reset();
            document.getElementById('chiusura_id').value = '';
        });

        document.querySelectorAll('.btn-edit-chiusura').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const c = JSON.parse(this.dataset.chiusura);
                form.action = azioneBase + '/' + c.id;
                metodo.value = 'PUT';
                titolo.textContent = 'Modifica chiusura';
                document.getElementById('chiusura_id').value = c.id;
                document.getElementById('chiusura_descrizione').value = c.descrizione ?? '';
                document.getElementById('chiusura_dal').value = c.dal ?? '';
                document.getElementById('chiusura_al').value = c.al ?? '';
                document.getElementById('chiusura_sede_id').value = c.sede_id ?? '';
                document.getElementById('chiusura_annuale').checked = !!c.annuale;
            });
        });

        @if ($errors->any() || $editChiusura)
            new bootstrap.Modal(document.getElementById('chiusuraModal')).show();
        @endif
    });
</script>
@endpush
@endif
