{{-- Campi dell'iscrizione a un centro estivo (#112): socio (solo nuova
     iscrizione), periodi, servizi e note, con il totale calcolato a vista.
     Il totale che conta è quello calcolato dal server al salvataggio. --}}
@php
    /** @var \App\Models\CentroEstivo $centro */
    /** @var \App\Models\IscrizioneCentroEstivo $iscrizione */
    $euro = fn ($valore) => '€ '.number_format((float) $valore, 2, ',', '.');
    $prezziPeriodi = $iscrizione->exists ? $iscrizione->periodi->pluck('pivot.prezzo', 'id') : collect();
    $prezziServizi = $iscrizione->exists ? $iscrizione->servizi->pluck('pivot.prezzo', 'id') : collect();
    $periodiScelti = collect(old('periodi', $prezziPeriodi->keys()->all()))->map(fn ($id) => (string) $id)->all();
    $serviziScelti = collect(old('servizi', $prezziServizi->keys()->all()))->map(fn ($id) => (string) $id)->all();
@endphp

<div class="row g-3">
    @unless ($iscrizione->exists)
        <div class="col-12">
            <label class="form-label" for="socioSearch">Socio da iscrivere *</label>
            <div class="position-relative">
                <div class="input-group">
                    <input type="text" class="form-control @error('socio_id') is-invalid @enderror" id="socioSearch" autocomplete="off"
                           placeholder="Cerca per nome o cognome" value="{{ old('socio_nome') }}">
                    <button type="button" class="btn btn-outline-secondary" id="socioClear" title="Togli il socio"><i class="bi bi-x-lg"></i></button>
                </div>
                <input type="hidden" name="socio_id" id="socioId" value="{{ old('socio_id') }}">
                <input type="hidden" name="socio_nome" id="socioNome" value="{{ old('socio_nome') }}">
                <div class="list-group position-absolute w-100 shadow" id="socioResults" style="z-index: 1056; display: none;"></div>
                @error('socio_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
            <div class="form-text">Spesso è un minore del nucleo familiare: la ricerca mostra età e nucleo. Il contatto per la segreteria è il tutore della sua scheda o, se manca, il capofamiglia.</div>
        </div>
    @endunless

    <div class="col-12 col-lg-6">
        <div class="form-label">Periodi *</div>
        @error('periodi')<div class="text-danger small mb-1">{{ $message }}</div>@enderror
        @foreach ($periodi as $periodo)
            @php
                $scelto = in_array($periodo->id, $periodiScelti, true);
                $occupatiPeriodo = (int) ($occupati[$periodo->id] ?? 0);
                $completo = $occupatiPeriodo >= $periodo->posti;
                $prezzo = $prezziPeriodi[$periodo->id] ?? $periodo->prezzo;
            @endphp
            <div class="form-check">
                <input class="form-check-input js-periodo" type="checkbox" name="periodi[]" value="{{ $periodo->id }}" id="periodo-{{ $periodo->id }}"
                       data-prezzo="{{ $prezzo }}" @checked($scelto) @disabled($completo && ! $scelto)>
                <label class="form-check-label" for="periodo-{{ $periodo->id }}">
                    {{ $periodo->etichetta }} — {{ $euro($prezzo) }}
                    <span class="small {{ $completo ? 'text-danger' : 'text-muted' }}">
                        ({{ $completo ? 'completo' : ($periodo->posti - $occupatiPeriodo).' posti liberi' }})
                    </span>
                </label>
            </div>
        @endforeach
    </div>

    <div class="col-12 col-lg-6">
        <div class="form-label">Servizi opzionali</div>
        @forelse ($servizi as $servizio)
            @php $prezzo = $prezziServizi[$servizio->id] ?? $servizio->prezzo; @endphp
            <div class="form-check">
                <input class="form-check-input js-servizio" type="checkbox" name="servizi[]" value="{{ $servizio->id }}" id="servizio-{{ $servizio->id }}"
                       data-prezzo="{{ $prezzo }}" data-per-periodo="{{ $servizio->per_periodo ? '1' : '0' }}" @checked(in_array($servizio->id, $serviziScelti, true))>
                <label class="form-check-label" for="servizio-{{ $servizio->id }}">
                    {{ $servizio->nome }} — {{ $euro($prezzo) }} {{ $servizio->per_periodo ? 'per periodo' : 'una tantum' }}
                    @if ($servizio->descrizione)<span class="small text-muted">({{ $servizio->descrizione }})</span>@endif
                </label>
            </div>
        @empty
            <p class="text-muted small mb-0">Nessun servizio opzionale per questo centro.</p>
        @endforelse
    </div>

    <div class="col-12">
        <label class="form-label" for="note">Note</label>
        <textarea class="form-control @error('note') is-invalid @enderror" id="note" name="note" rows="2" maxlength="5000"
                  placeholder="Es. allergie, chi ritira il bambino">{{ old('note', $iscrizione->note) }}</textarea>
        @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>

    <div class="col-12">
        <div class="alert alert-light border mb-0 d-flex justify-content-between align-items-center">
            <span>Totale <span class="small text-muted">(diventa la quota da pagare)</span></span>
            <strong class="fs-5" id="totaleIscrizione">{{ $euro($iscrizione->totale ?? 0) }}</strong>
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce>
    (function () {
        const totale = document.getElementById('totaleIscrizione');
        const formato = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' });

        function ricalcola() {
            const periodi = Array.from(document.querySelectorAll('.js-periodo:checked'));
            let somma = periodi.reduce((t, el) => t + parseFloat(el.dataset.prezzo || '0'), 0);
            document.querySelectorAll('.js-servizio:checked').forEach(function (el) {
                const prezzo = parseFloat(el.dataset.prezzo || '0');
                somma += el.dataset.perPeriodo === '1' ? prezzo * periodi.length : prezzo;
            });
            totale.textContent = formato.format(Math.round(somma * 100) / 100);
        }

        document.querySelectorAll('.js-periodo, .js-servizio').forEach(el => el.addEventListener('change', ricalcola));
        ricalcola();

        const searchInput = document.getElementById('socioSearch');
        if (!searchInput) { return; }
        const socioId = document.getElementById('socioId');
        const socioNome = document.getElementById('socioNome');
        const results = document.getElementById('socioResults');
        let debounceTimer = null;

        document.getElementById('socioClear').addEventListener('click', function () {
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
                fetch('{{ route('centri-estivi.cerca-soci') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                    .then(r => r.json())
                    .then(items => {
                        results.innerHTML = '';
                        items.forEach(function (item) {
                            const b = document.createElement('button');
                            b.type = 'button';
                            b.className = 'list-group-item list-group-item-action';
                            b.textContent = item.nome_completo;
                            if (item.dettaglio) {
                                const d = document.createElement('span');
                                d.className = 'small text-muted ms-2';
                                d.textContent = item.dettaglio;
                                b.appendChild(d);
                            }
                            b.addEventListener('click', function () {
                                socioId.value = item.id;
                                socioNome.value = item.nome_completo;
                                searchInput.value = item.nome_completo;
                                results.style.display = 'none';
                            });
                            results.appendChild(b);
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
