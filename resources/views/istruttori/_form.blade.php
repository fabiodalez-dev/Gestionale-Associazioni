{{-- Campi del form istruttore (#103): creazione o modifica. --}}
@php
    /** @var \App\Models\Istruttore $istruttore */
@endphp

<div class="row g-3">
    <div class="col-12">
        <label class="form-label" for="socioSearch">Socio collegato</label>
        <div class="position-relative">
            <div class="input-group">
                <input type="text" class="form-control @error('socio_id') is-invalid @enderror" id="socioSearch" autocomplete="off"
                       placeholder="Cerca un socio per nome o cognome (facoltativo)"
                       value="{{ old('socio_nome', $istruttore->socio?->nome_completo) }}">
                <button type="button" class="btn btn-outline-secondary" id="socioClear" title="Scollega il socio"><i class="bi bi-x-lg"></i></button>
            </div>
            <input type="hidden" name="socio_id" id="socioId" value="{{ old('socio_id', $istruttore->socio_id) }}">
            <input type="hidden" name="socio_nome" id="socioNome" value="{{ old('socio_nome', $istruttore->socio?->nome_completo) }}">
            <div class="list-group position-absolute w-100 shadow" id="socioResults" style="z-index: 1056; display: none;"></div>
            @error('socio_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        </div>
        <div class="form-text">Con un socio collegato, nome, cognome e codice fiscale lasciati vuoti si prendono dalla sua anagrafica.</div>
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="nome">Nome</label>
        <input type="text" class="form-control @error('nome') is-invalid @enderror" id="nome" name="nome" maxlength="100"
               value="{{ old('nome', $istruttore->nome) }}">
        @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="cognome">Cognome</label>
        <input type="text" class="form-control @error('cognome') is-invalid @enderror" id="cognome" name="cognome" maxlength="100"
               value="{{ old('cognome', $istruttore->cognome) }}">
        @error('cognome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="codice_fiscale">Codice fiscale</label>
        <input type="text" class="form-control text-uppercase @error('codice_fiscale') is-invalid @enderror" id="codice_fiscale" name="codice_fiscale" maxlength="16"
               value="{{ old('codice_fiscale', $istruttore->codice_fiscale) }}">
        @error('codice_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="qualifica">Qualifica</label>
        <input type="text" class="form-control @error('qualifica') is-invalid @enderror" id="qualifica" name="qualifica" maxlength="150"
               value="{{ old('qualifica', $istruttore->qualifica) }}" placeholder="Es. istruttore, allenatore, preparatore atletico">
        @error('qualifica')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="disciplina">Disciplina</label>
        <input type="text" class="form-control @error('disciplina') is-invalid @enderror" id="disciplina" name="disciplina" maxlength="150"
               value="{{ old('disciplina', $istruttore->disciplina) }}">
        @error('disciplina')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="tariffa_oraria">Tariffa oraria (€) *</label>
        <input type="number" step="0.01" min="0" class="form-control @error('tariffa_oraria') is-invalid @enderror" id="tariffa_oraria" name="tariffa_oraria" required
               value="{{ old('tariffa_oraria', $istruttore->tariffa_oraria ?? '0.00') }}">
        @error('tariffa_oraria')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Vale per le ore registrate da qui in avanti: le ore già registrate tengono la loro tariffa.</div>
    </div>
    <div class="col-12 col-md-8 d-flex align-items-center">
        <div class="form-check form-switch">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" role="switch" value="1" id="attivo" name="attivo" @checked(old('attivo', $istruttore->attivo ?? true))>
            <label class="form-check-label" for="attivo">Attivo</label>
        </div>
    </div>
    <div class="col-12">
        <label class="form-label" for="note">Note</label>
        <textarea class="form-control @error('note') is-invalid @enderror" id="note" name="note" rows="3" maxlength="5000">{{ old('note', $istruttore->note) }}</textarea>
        @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>

@push('scripts')
<script @cspNonce>
    (function () {
        const searchInput = document.getElementById('socioSearch');
        const socioId = document.getElementById('socioId');
        const socioNome = document.getElementById('socioNome');
        const results = document.getElementById('socioResults');
        const clear = document.getElementById('socioClear');
        let debounceTimer = null;

        if (!searchInput) { return; }

        clear.addEventListener('click', function () {
            socioId.value = '';
            socioNome.value = '';
            searchInput.value = '';
            results.style.display = 'none';
        });

        searchInput.addEventListener('input', function () {
            socioId.value = '';
            socioNome.value = '';
            clearTimeout(debounceTimer);
            const q = this.value.trim();
            if (q.length < 1) { results.style.display = 'none'; return; }
            debounceTimer = setTimeout(function () {
                fetch('{{ route('istruttori.cerca-soci') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                    .then(r => r.json())
                    .then(items => {
                        results.innerHTML = '';
                        items.forEach(function (item) {
                            const a = document.createElement('button');
                            a.type = 'button';
                            a.className = 'list-group-item list-group-item-action';
                            a.textContent = item.nome_completo;
                            a.addEventListener('click', function () {
                                socioId.value = item.id;
                                socioNome.value = item.nome_completo;
                                searchInput.value = item.nome_completo;
                                results.style.display = 'none';
                            });
                            results.appendChild(a);
                        });
                        results.style.display = items.length ? 'block' : 'none';
                    });
            }, 300);
        });

        document.addEventListener('click', function (e) {
            if (!results.contains(e.target) && e.target !== searchInput) {
                results.style.display = 'none';
            }
        });
    })();
</script>
@endpush
