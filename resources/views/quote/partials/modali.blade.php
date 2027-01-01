{{--
    Finestre per creare o modificare una quota e per registrare un pagamento,
    con il loro script. Una volta per pagina, fuori dai tab. Richiede
    $annoSociale, $hasStripe, $hasPayPal, $asdAttiva e $corsiAttivi. Con $socioFisso (scheda
    del socio) il socio non si sceglie e si torna alla scheda.
--}}
@php
    $socioFisso ??= null;
    $nomeSocioFisso = $socioFisso === null ? '' : trim($socioFisso->cognome.' '.$socioFisso->nome);
    // Chi può solo modificare usa la stessa finestra
    $scriveQuote = auth()->user()?->can('create', \App\Models\Quota::class) || auth()->user()?->can('update', new \App\Models\Quota);
@endphp
@if ($scriveQuote)
<div class="modal fade" id="quotaModal" tabindex="-1" aria-hidden="true" aria-labelledby="quotaModalTitle">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('quote.store') }}" id="quotaForm" class="modal-content">
            @csrf
            <input type="hidden" name="_method" value="POST" id="quotaFormMethod">
            @if ($socioFisso)
                <input type="hidden" name="da" value="socio">
                <input type="hidden" name="_form" value="quota">
            @endif
            <div class="modal-header">
                <h5 class="modal-title" id="quotaModalTitle">Nuova Quota</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3 position-relative">
                    <label for="socioSearch" class="form-label">Socio *</label>
                    <input type="text" class="form-control" id="socioSearch" autocomplete="off" placeholder="Cerca socio per nome o cognome..." value="{{ $nomeSocioFisso }}" @readonly($socioFisso !== null)>
                    <input type="hidden" name="socio_id" id="socioId" value="{{ $socioFisso?->id }}">
                    <div class="list-group position-absolute w-100 shadow" id="socioResults" style="z-index: 1056; display: none;"></div>
                    {{-- style.css mostra sempre .invalid-feedback: qui decide lo script --}}
                    <div class="invalid-feedback" id="socioErrore" hidden>Seleziona un socio dall'elenco.</div>
                </div>
                <div class="row">
                    <div class="col-6 mb-3">
                        <label for="quotaAnno" class="form-label">Anno *</label>
                        <input type="number" class="form-control" name="anno" id="quotaAnno" value="{{ $annoSociale->corrente() }}" min="2000" max="2100" required>
                        @if ($annoSociale->stagionale())
                            <div class="form-text">Anno di inizio {{ $annoSociale->sociale() ? "dell'anno sociale" : 'della stagione' }} ({{ $annoSociale->corrente() }} = {{ $annoSociale->etichetta($annoSociale->corrente()) }}).</div>
                        @endif
                    </div>
                    <div class="col-6 mb-3">
                        <label for="quotaImporto" class="form-label">Importo (&euro;) *</label>
                        <input type="number" class="form-control" name="importo" id="quotaImporto" step="0.01" min="0.01" value="50.00" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="quotaScadenza" class="form-label">Data Scadenza *</label>
                    <input type="date" class="form-control" name="data_scadenza" id="quotaScadenza" required>
                </div>
                <div class="mb-3">
                    <label for="quotaCategoria" class="form-label">Categoria *</label>
                    <select class="form-select" name="categoria" id="quotaCategoria" aria-describedby="quotaCategoriaAiuto" required>
                        @foreach (\App\Models\Quota::CATEGORIE_A_MANO as $categoria)
                            {{-- Senza corsi restano la quota associativa e «Altro» --}}
                            @if ($corsiAttivi || in_array($categoria, [\App\Models\Quota::CATEGORIA_ASSOCIATIVA, \App\Models\Quota::CATEGORIA_ALTRO], true))
                                <option value="{{ $categoria }}">{{ \App\Models\Quota::CATEGORIE[$categoria] }}</option>
                            @endif
                        @endforeach
                    </select>
                    <div class="form-text" id="quotaCategoriaAiuto">Solo la quota associativa dà la tessera e conta per rinnovi e voto.</div>
                </div>
                <div class="mb-3">
                    <label for="quotaTipo" class="form-label">Descrizione *</label>
                    <input type="text" class="form-control" name="tipo" id="quotaTipo" value="Quota Associativa" maxlength="100" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
@endif

{{-- Modal registra pagamento --}}
<div class="modal fade" id="pagamentoModal" tabindex="-1" aria-hidden="true" aria-labelledby="pagamentoModal-titolo">
    <div class="modal-dialog">
        <form method="POST" action="" id="pagamentoForm" class="modal-content">
            @csrf
            @if ($socioFisso)
                <input type="hidden" name="da" value="socio">
                <input type="hidden" name="_form" value="pagamento_quota">
            @endif
            <div class="modal-header">
                <h5 class="modal-title" id="pagamentoModal-titolo">Registra Pagamento</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1"><strong>Socio:</strong> <span id="pagamentoSocio"></span></p>
                <p><strong>Importo:</strong> &euro; <span id="pagamentoImporto"></span></p>
                <div class="mb-3">
                    <label for="paymentMethod" class="form-label">Metodo di pagamento *</label>
                    <select class="form-select" name="payment_method" id="paymentMethod" required>
                        <option value="contanti">Contanti</option>
                        <option value="bonifico">Bonifico</option>
                        <option value="carta">Carta</option>
                        <option value="altro">Altro</option>
                        @if ($hasStripe)<option value="stripe">Genera link Stripe</option>@endif
                        @if ($hasPayPal)<option value="paypal">Genera link PayPal</option>@endif
                    </select>
                </div>
                <div class="mb-3" id="paymentDateWrapper">
                    <label for="paymentDate" class="form-label">Data pagamento *</label>
                    <input type="date" class="form-control" name="payment_date" id="paymentDate" value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}">
                </div>
                @if ($asdAttiva)
                    {{-- Chi ha pagato, stampato sulla ricevuta (modalità ASD/SSD): per i minorenni il tutore --}}
                    <div class="row g-2 mb-3" id="paganteWrapper">
                        <div class="col-sm-7">
                            <label for="paganteNome" class="form-label">Pagato da</label>
                            <input type="text" class="form-control" name="pagante_nome" id="paganteNome" maxlength="200" autocomplete="off">
                        </div>
                        <div class="col-sm-5">
                            <label for="paganteCf" class="form-label">Codice fiscale</label>
                            <input type="text" class="form-control text-uppercase" name="pagante_codice_fiscale" id="paganteCf" maxlength="16" autocomplete="off">
                        </div>
                        <div class="col-12 form-text mt-1">Va sulla ricevuta. Vuoto: ha pagato il socio (per un minorenne, il tutore della scheda). Solo per i pagamenti registrati qui, non per i link online.</div>
                    </div>
                @endif
                <div class="alert alert-info d-none" id="onlineNote">
                    <i class="bi bi-info-circle me-1"></i>Verrà generato un link di pagamento online da inviare al socio.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary">Conferma</button>
            </div>
        </form>
    </div>
</div>

{{-- Annullo di una quota non pagata --}}
<div class="modal fade" id="annullaQuotaModal" tabindex="-1" aria-labelledby="annullaQuotaTitolo" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="" id="annullaQuotaForm" class="modal-content">
            @csrf
            @if ($socioFisso)<input type="hidden" name="da" value="socio">@endif
            <div class="modal-header">
                <h5 class="modal-title" id="annullaQuotaTitolo">Annulla la quota</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2"><strong id="annullaQuotaNome"></strong></p>
                <p class="small text-muted">Non è più dovuta: esce da totali, solleciti, addebiti SEPA e area soci, e un link di pagamento già spedito non vale più. Resta in elenco con il filtro «Annullate» e si può ripristinare.</p>
                <label for="annullaQuotaMotivo" class="form-label">Motivo *</label>
                <input type="text" class="form-control" name="motivo" id="annullaQuotaMotivo" maxlength="255" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
                <button type="submit" class="btn btn-danger">Annulla la quota</button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    // --- Copia link pagamento ---
    const copyBtn = document.getElementById('copyPaymentLink');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            const input = document.getElementById('paymentLinkInput');
            input.select();
            navigator.clipboard.writeText(input.value).then(() => {
                copyBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Copiato';
            });
        });
    }

    // --- Autocomplete socio (debounce 300ms) ---
    const searchInput = document.getElementById('socioSearch');
    const socioId = document.getElementById('socioId');
    const results = document.getElementById('socioResults');
    let debounceTimer = null;

    // Socio già scelto (scheda del socio): niente ricerca
    function erroreSocio(mostra) {
        searchInput.classList.toggle('is-invalid', mostra);
        document.getElementById('socioErrore').hidden = !mostra;
    }

    if (searchInput && !searchInput.readOnly) {
        searchInput.addEventListener('input', function () {
            socioId.value = '';
            clearTimeout(debounceTimer);
            const q = this.value.trim();
            if (q.length < 1) { results.style.display = 'none'; return; }
            debounceTimer = setTimeout(function () {
                fetch('{{ route('quote.soci-search') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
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
                                searchInput.value = item.nome_completo;
                                erroreSocio(false);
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
    }

    // --- Validazione client: blocca submit senza socio selezionato ---
    const quotaForm = document.getElementById('quotaForm');
    if (quotaForm) {
        quotaForm.addEventListener('submit', function (e) {
            if (!socioId.value) {
                e.preventDefault();
                erroreSocio(true);
            }
        });
    }

    // --- Categoria: la descrizione la segue finché non è scritta a mano ---
    const categoria = document.getElementById('quotaCategoria');
    const descrizione = document.getElementById('quotaTipo');
    if (categoria) {
        categoria.addEventListener('change', function () {
            const nomi = Array.from(categoria.options, (o) => o.text.toLowerCase());
            if (descrizione.value.trim() === '' || nomi.includes(descrizione.value.trim().toLowerCase())) {
                descrizione.value = categoria.value === 'altro' ? '' : categoria.selectedOptions[0].text;
            }
        });
    }

    // La categoria di una quota già nata altrove può non essere fra quelle che si scelgono
    function scegliCategoria(valore, nome, fissa) {
        categoria.querySelectorAll('[data-aggiunta]').forEach((o) => o.remove());
        if (!Array.from(categoria.options).some((o) => o.value === valore)) {
            const opzione = new Option(nome, valore);
            opzione.dataset.aggiunta = '1';
            categoria.add(opzione);
        }
        categoria.value = valore;
        categoria.disabled = fissa;
    }

    // --- Modal modifica quota (precompila dal data-* della riga) ---
    document.querySelectorAll('[data-quota-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const d = JSON.parse(this.dataset.quotaEdit);
            document.getElementById('quotaModalTitle').textContent = 'Modifica Quota';
            quotaForm.action = d.update_url;
            document.getElementById('quotaFormMethod').value = 'PUT';
            socioId.value = d.socio_id;
            searchInput.value = d.socio_nome;
            erroreSocio(false);
            document.getElementById('quotaAnno').value = d.anno;
            document.getElementById('quotaImporto').value = d.importo;
            document.getElementById('quotaScadenza').value = d.data_scadenza;
            document.getElementById('quotaTipo').value = d.tipo;
            scegliCategoria(d.categoria, d.categoria_nome, d.categoria_fissa);
        });
    });

    const btnNuova = document.getElementById('btnNuovaQuota');
    if (btnNuova) {
        btnNuova.addEventListener('click', function () {
            document.getElementById('quotaModalTitle').textContent = 'Nuova Quota';
            erroreSocio(false);
            quotaForm.action = '{{ route('quote.store') }}';
            scegliCategoria('associativa', '', false);
            quotaForm.reset();
            document.getElementById('quotaFormMethod').value = 'POST';
            socioId.value = '{{ $socioFisso?->id }}';
        });
    }

    // --- Modal pagamento ---
    document.querySelectorAll('[data-quota-pay]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const d = JSON.parse(this.dataset.quotaPay);
            document.getElementById('pagamentoForm').action = d.pay_url;
            document.getElementById('pagamentoSocio').textContent = d.socio_nome;
            document.getElementById('pagamentoImporto').textContent = d.importo;
            const paganteNome = document.getElementById('paganteNome');
            if (paganteNome) {
                paganteNome.value = d.pagante_nome || '';
                document.getElementById('paganteCf').value = d.pagante_codice_fiscale || '';
            }
        });
    });

    // --- Modal annullo ---
    document.querySelectorAll('[data-quota-annulla]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const d = JSON.parse(this.dataset.quotaAnnulla);
            document.getElementById('annullaQuotaForm').action = d.url;
            document.getElementById('annullaQuotaNome').textContent = d.quota;
            document.getElementById('annullaQuotaMotivo').value = '';
        });
    });

    // --- Toggle campo data per metodi online ---
    const methodSelect = document.getElementById('paymentMethod');
    if (methodSelect) {
        methodSelect.addEventListener('change', function () {
            const online = this.value === 'stripe' || this.value === 'paypal';
            document.getElementById('paymentDateWrapper').classList.toggle('d-none', online);
            document.getElementById('onlineNote').classList.toggle('d-none', !online);
            // Il link online non porta il pagante: campi nascosti e non inviati
            const pagante = document.getElementById('paganteWrapper');
            if (pagante) {
                pagante.classList.toggle('d-none', online);
                pagante.querySelectorAll('input').forEach((campo) => { campo.disabled = online; });
            }
        });
    }
});
</script>
@endpush
