@extends('layouts.app')

@section('title', 'Inventario - '.session('app_name', config('app.name')))

@php
    $etichetteStato = [
        \App\Models\Attrezzatura::STATO_BUONO => ['Buono', 'success'],
        \App\Models\Attrezzatura::STATO_DA_RIPARARE => ['Da riparare', 'warning'],
        \App\Models\Attrezzatura::STATO_FUORI_USO => ['Fuori uso (fermo)', 'danger'],
        \App\Models\Attrezzatura::STATO_PERSO => ['Perso', 'dark'],
    ];
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-box-seam me-2"></i>Inventario</h1>
            <p class="text-muted mb-0">Attrezzature di {{ session('associazione_nome', 'Manager') }}</p>
        </div>
        <div class="d-flex gap-2">
            @if (Route::has('revisioni-inventario.index'))
                <a href="{{ route('revisioni-inventario.index') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-clipboard-check me-1"></i>Revisioni
                </a>
            @endif
            @if (Route::has('prestiti.index'))
                <a href="{{ route('prestiti.index') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left-right me-1"></i>Prestiti
                </a>
            @endif
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#attrezzaturaModal" id="btnNuovaAttrezzatura">
                <i class="bi bi-plus-lg me-1"></i>Nuova attrezzatura
            </button>
        </div>
    </div>

    <form method="GET" action="{{ route('attrezzature.index') }}" class="row g-2 mb-3 align-items-end">
        <div class="col-12 col-md-5">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" name="search" value="{{ $search }}" class="form-control"
                       placeholder="Cerca per nome, codice, categoria o ubicazione...">
            </div>
        </div>
        <div class="col-auto">
            <select name="stato" class="form-select">
                <option value="">Tutti gli stati</option>
                @foreach ($stati as $st)
                    <option value="{{ $st }}" @selected($statoAttivo === $st)>{{ $etichetteStato[$st][0] ?? $st }}</option>
                @endforeach
            </select>
        </div>
        @if ($categorie !== [])
            <div class="col-auto">
                <select name="categoria" class="form-select" aria-label="Categoria">
                    <option value="">Tutte le categorie</option>
                    @foreach ($categorie as $cat)
                        <option value="{{ $cat }}" @selected($categoriaAttiva === $cat)>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-primary">Filtra</button>
            @if ($search !== '' || $statoAttivo !== '' || $categoriaAttiva !== '')
                <a href="{{ route('attrezzature.index') }}" class="btn btn-outline-secondary">Azzera</a>
            @endif
        </div>
    </form>

    {{-- Stampa etichette: le checkbox delle righe appartengono a questo form (attributo form) --}}
    <form method="POST" action="{{ route('attrezzature.etichette') }}" id="etichetteForm" target="_blank"
          class="d-flex flex-wrap gap-2 align-items-center mb-2">
        @csrf
        <select name="formato" class="form-select form-select-sm w-auto" aria-label="Formato del foglio di etichette">
            @foreach ($formatiEtichette as $codiceFormato => $descrizioneFormato)
                <option value="{{ $codiceFormato }}">{{ $descrizioneFormato }}</option>
            @endforeach
        </select>
        <button type="submit" class="btn btn-sm btn-outline-primary" id="btnStampaEtichette" disabled>
            <i class="bi bi-printer me-1"></i>Stampa etichette (<span id="contaSelezionate">0</span>)
        </button>
        <span class="small text-muted">Un'etichetta per attrezzatura, con codice a barre e QR della scheda.</span>
    </form>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="text-center" style="width: 1%">
                            <input type="checkbox" class="form-check-input" id="selezionaTutte" aria-label="Seleziona tutte">
                        </th>
                        <th>Codice</th>
                        <th>Nome</th>
                        <th>Categoria</th>
                        <th class="text-center">Quantità</th>
                        <th class="text-center">Disponibili</th>
                        <th>Stato</th>
                        <th>Ubicazione</th>
                        <th class="text-end">Valore unit.</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($attrezzature as $a)
                        @php
                            $inPrestito = (int) ($a->quantita_in_prestito ?? 0);
                            $disponibili = $a->fermo() || $a->in_viaggio ? 0 : max(0, (int) $a->quantita - $inPrestito);
                            [$statoLabel, $statoColor] = $etichetteStato[$a->stato] ?? [$a->stato, 'secondary'];
                        @endphp
                        <tr>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input seleziona-etichetta" name="ids[]" value="{{ $a->id }}"
                                       form="etichetteForm" aria-label="Seleziona {{ $a->nome }}">
                            </td>
                            <td><code>{{ $a->codice_inventario ?: '-' }}</code></td>
                            <td>
                                <a href="{{ route('attrezzature.show', $a) }}"><strong>{{ $a->nome }}</strong></a>
                                @if ($a->descrizione)
                                    <div class="text-muted small">{{ \Illuminate\Support\Str::limit($a->descrizione, 60) }}</div>
                                @endif
                                @if ($a->prossimo_controllo !== null && $a->stato !== \App\Models\Attrezzatura::STATO_PERSO)
                                    @php $prossimo = \Illuminate\Support\Carbon::parse($a->prossimo_controllo); @endphp
                                    @if ($prossimo->lt(\App\Support\OraItaliana::giorno()))
                                        <div><span class="badge bg-danger">Controllo scaduto il {{ $prossimo->format('d/m/Y') }}</span></div>
                                    @else
                                        <div class="text-muted small">Prossimo controllo: {{ $prossimo->format('d/m/Y') }}</div>
                                    @endif
                                @endif
                            </td>
                            <td>{{ $a->categoria ?: '-' }}</td>
                            <td class="text-center">{{ $a->quantita }}</td>
                            <td class="text-center">
                                <span class="badge {{ $disponibili > 0 ? 'bg-success' : 'bg-secondary' }}">{{ $disponibili }}</span>
                            </td>
                            <td><span class="badge bg-{{ $statoColor }}">{{ $statoLabel }}</span></td>
                            <td>{{ $a->spazio?->nome ?: ($a->ubicazione ?: '-') }}</td>
                            <td class="text-end">{{ $a->valore_unitario !== null ? '€ '.number_format((float) $a->valore_unitario, 2, ',', '.') : '-' }}</td>
                            <td class="text-end">
                                @php
                                    $aJson = json_encode([
                                        'id' => $a->id,
                                        'nome' => $a->nome,
                                        'codice_inventario' => $a->codice_inventario,
                                        'categoria' => $a->categoria,
                                        'descrizione' => $a->descrizione,
                                        'quantita' => $a->quantita,
                                        'valore_unitario' => $a->valore_unitario,
                                        'stato' => $a->stato,
                                        'spazio_id' => $a->spazio_id,
                                        'ubicazione' => $a->ubicazione,
                                    ]);
                                @endphp
                                <form method="POST" action="{{ route('attrezzature.etichette') }}" class="d-inline" target="_blank">
                                    @csrf
                                    <input type="hidden" name="ids[]" value="{{ $a->id }}">
                                    <input type="hidden" name="formato" value="{{ array_key_first($formatiEtichette) }}">
                                    <button class="btn btn-sm btn-outline-secondary" type="submit" title="Stampa etichetta">
                                        <i class="bi bi-printer"></i><span class="visually-hidden">Stampa etichetta</span>
                                    </button>
                                </form>
                                <button class="btn btn-sm btn-outline-primary btn-edit-attrezzatura" type="button"
                                        data-bs-toggle="modal" data-bs-target="#attrezzaturaModal"
                                        data-attrezzatura="{{ $aJson }}">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" action="{{ route('attrezzature.destroy', $a) }}" class="d-inline"
                                      data-conferma="Eliminare questa attrezzatura?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">Nessuna attrezzatura nell'inventario.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $attrezzature->links() }}</div>

    {{-- Modale crea/modifica attrezzatura --}}
    <div class="modal fade" id="attrezzaturaModal" tabindex="-1" aria-hidden="true" aria-labelledby="attrezzaturaModalTitolo">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="{{ route('attrezzature.store') }}" id="attrezzaturaForm">
                    @csrf
                    <input type="hidden" name="_method" id="attrezzatura_method" value="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="attrezzaturaModalTitolo">Nuova attrezzatura</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="attrezzatura_nome" class="form-label">Nome <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('nome') is-invalid @enderror" id="attrezzatura_nome" name="nome"
                                   value="{{ old('nome') }}" maxlength="150" required>
                            @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="attrezzatura_codice" class="form-label">Codice inventario</label>
                                <input type="text" class="form-control @error('codice_inventario') is-invalid @enderror" id="attrezzatura_codice"
                                       name="codice_inventario" value="{{ old('codice_inventario') }}" maxlength="40" placeholder="Automatico (ATT-000001)">
                                @error('codice_inventario')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="attrezzatura_categoria" class="form-label">Categoria</label>
                                <input type="text" class="form-control @error('categoria') is-invalid @enderror" id="attrezzatura_categoria"
                                       name="categoria" value="{{ old('categoria') }}" maxlength="100" list="attrezzatura_categorie" placeholder="Es. Audio">
                                <datalist id="attrezzatura_categorie">
                                    @foreach ($categorie as $cat)
                                        <option value="{{ $cat }}"></option>
                                    @endforeach
                                </datalist>
                                @error('categoria')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="attrezzatura_descrizione" class="form-label">Descrizione</label>
                            <textarea class="form-control @error('descrizione') is-invalid @enderror" id="attrezzatura_descrizione"
                                      name="descrizione" rows="2">{{ old('descrizione') }}</textarea>
                            @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label for="attrezzatura_quantita" class="form-label">Quantità <span class="text-danger">*</span></label>
                                <input type="number" min="1" class="form-control @error('quantita') is-invalid @enderror"
                                       id="attrezzatura_quantita" name="quantita" value="{{ old('quantita', 1) }}" required>
                                @error('quantita')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="attrezzatura_valore" class="form-label">Valore unit. (€)</label>
                                <input type="text" inputmode="decimal" class="form-control @error('valore_unitario') is-invalid @enderror"
                                       id="attrezzatura_valore" name="valore_unitario" value="{{ old('valore_unitario') }}" placeholder="0,00">
                                @error('valore_unitario')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="attrezzatura_stato" class="form-label">Stato <span class="text-danger">*</span></label>
                                <select class="form-select @error('stato') is-invalid @enderror" id="attrezzatura_stato" name="stato" required>
                                    @foreach ($stati as $st)
                                        <option value="{{ $st }}" @selected(old('stato', \App\Models\Attrezzatura::STATO_BUONO) === $st)>
                                            {{ $etichetteStato[$st][0] ?? $st }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('stato')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Fuori uso: tutti i pezzi sono fermi e non si prestano.</div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="attrezzatura_spazio_id" class="form-label">Spazio (ubicazione)</label>
                                <select class="form-select @error('spazio_id') is-invalid @enderror" id="attrezzatura_spazio_id" name="spazio_id">
                                    <option value="">— Nessuno —</option>
                                    @foreach ($spazi as $sp)
                                        <option value="{{ $sp->id }}" @selected(old('spazio_id') === $sp->id)>{{ $sp->nome }}</option>
                                    @endforeach
                                </select>
                                @error('spazio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="attrezzatura_ubicazione" class="form-label">Ubicazione (libera)</label>
                                <input type="text" class="form-control @error('ubicazione') is-invalid @enderror" id="attrezzatura_ubicazione"
                                       name="ubicazione" value="{{ old('ubicazione') }}" maxlength="200" placeholder="Es. Magazzino">
                                @error('ubicazione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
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
@endsection

@push('scripts')
<script @cspNonce>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('attrezzaturaForm');
        const titolo = document.getElementById('attrezzaturaModalTitolo');
        const metodo = document.getElementById('attrezzatura_method');
        const azioneBase = "{{ route('attrezzature.store') }}";

        document.getElementById('btnNuovaAttrezzatura')?.addEventListener('click', function () {
            form.action = azioneBase;
            metodo.value = 'POST';
            titolo.textContent = 'Nuova attrezzatura';
            form.reset();
            document.getElementById('attrezzatura_quantita').value = 1;
        });

        document.querySelectorAll('.btn-edit-attrezzatura').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const a = JSON.parse(this.dataset.attrezzatura);
                form.action = azioneBase + '/' + a.id;
                metodo.value = 'PUT';
                titolo.textContent = 'Modifica attrezzatura';
                document.getElementById('attrezzatura_nome').value = a.nome ?? '';
                document.getElementById('attrezzatura_codice').value = a.codice_inventario ?? '';
                document.getElementById('attrezzatura_categoria').value = a.categoria ?? '';
                document.getElementById('attrezzatura_descrizione').value = a.descrizione ?? '';
                document.getElementById('attrezzatura_quantita').value = a.quantita ?? 1;
                document.getElementById('attrezzatura_valore').value = a.valore_unitario ?? '';
                document.getElementById('attrezzatura_stato').value = a.stato ?? '';
                document.getElementById('attrezzatura_spazio_id').value = a.spazio_id ?? '';
                document.getElementById('attrezzatura_ubicazione').value = a.ubicazione ?? '';
            });
        });

        // Selezione per la stampa delle etichette
        const caselle = document.querySelectorAll('.seleziona-etichetta');
        const btnStampa = document.getElementById('btnStampaEtichette');
        const conta = document.getElementById('contaSelezionate');
        const aggiornaSelezione = function () {
            const n = Array.from(caselle).filter(function (c) { return c.checked; }).length;
            conta.textContent = String(n);
            btnStampa.disabled = n === 0;
        };
        caselle.forEach(function (c) { c.addEventListener('change', aggiornaSelezione); });
        document.getElementById('selezionaTutte')?.addEventListener('change', function () {
            const stato = this.checked;
            caselle.forEach(function (c) { c.checked = stato; });
            aggiornaSelezione();
        });

        @if ($errors->any())
            new bootstrap.Modal(document.getElementById('attrezzaturaModal')).show();
        @endif
    });
</script>
@endpush
