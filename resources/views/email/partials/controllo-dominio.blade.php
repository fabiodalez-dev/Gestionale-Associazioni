{{-- Controllo del dominio del mittente. Parte solo quando lo si chiede e non blocca la pagina --}}
<div class="card mb-4" id="controlloDominio">
    <div class="card-header"><i class="bi bi-shield-check me-2"></i>Il dominio del mittente</div>
    <div class="card-body">
        <p>Tre record nel DNS del dominio dicono a Gmail e agli altri che le tue email sono vere: SPF, DKIM e DMARC. Senza, finiscono più facilmente nello spam.</p>
        <div id="esitoDominio" aria-live="polite">@include('email.partials.esito-dominio')</div>
        <form method="POST" action="{{ route('email-impostazioni.controlla-dominio') }}" id="controlloDominioForm">
            @csrf
            <label class="form-label" for="dkim_selettore">Selettore DKIM (facoltativo)</label>
            <div class="d-flex flex-wrap gap-2">
                <input type="text" class="form-control @error('dkim_selettore') is-invalid @enderror" style="max-width: 220px;" id="dkim_selettore" name="dkim_selettore" maxlength="63"
                       value="{{ old('dkim_selettore', $settings?->dkim_selettore) }}" autocapitalize="none" autocomplete="off" spellcheck="false">
                <button type="submit" class="btn btn-outline-primary" @disabled(! $isConfigured || ! $dnsDisponibile)><i class="bi bi-search me-1"></i>Controlla il dominio</button>
            </div>
            <div class="form-text">Se non lo conosci lascia vuoto: si provano i più comuni. Dopo il primo controllo il gestionale lo ripete ogni mese e, se qualcosa cambia, lo scrive nella dashboard.</div>
            @unless ($isConfigured)
                <p class="text-muted mt-2 mb-0">Salva prima la configurazione SMTP.</p>
            @endunless
        </form>
        <details class="mt-3">
            <summary>Come controllare a mano</summary>
            <ol class="mt-2 mb-0">
                <li>Manda un'email di test a una casella Gmail.</li>
                <li>Aprila da computer, premi i tre puntini e scegli «Mostra originale».</li>
                <li>In alto ci sono SPF, DKIM e DMARC: devono dire «PASS».</li>
                <li>Se uno manca o dice «FAIL», scrivi a chi gestisce il dominio e indica il server di posta che usi.</li>
            </ol>
            <p class="mt-2 mb-0">Dal 1° febbraio 2024 Gmail chiede SPF o DKIM a tutti, e tutti e tre i record a chi manda più di 5.000 messaggi al giorno: <a href="https://support.google.com/a/answer/81126?hl=it" target="_blank" rel="noopener">le regole di Google</a>.</p>
        </details>
    </div>
</div>

@push('scripts')
<script @cspNonce>
document.getElementById('controlloDominioForm').addEventListener('submit', function (e) {
    e.preventDefault();
    const form = this;
    const esito = document.getElementById('esitoDominio');
    const pulsante = form.querySelector('button[type="submit"]');
    const avviso = function (testo, classe) {
        const p = document.createElement('p');
        p.className = classe;
        p.textContent = testo;
        esito.replaceChildren(p);
    };
    const attesa = new AbortController();
    const timer = setTimeout(function () { attesa.abort(); }, 40000);
    pulsante.disabled = true;
    avviso('Controllo in corso…', 'text-muted');
    fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' }, signal: attesa.signal })
        .then(function (r) { return r.json(); })
        .then(function (dati) {
            // HTML preparato dal server, con i testi del DNS già resi innocui
            if (dati.html) { esito.innerHTML = dati.html; } else { avviso(dati.message || 'Controllo non riuscito.', 'text-danger'); }
        })
        .catch(function () { avviso('Il controllo non ha risposto in tempo. Riprova tra qualche minuto.', 'text-danger'); })
        .finally(function () { clearTimeout(timer); pulsante.disabled = false; });
});
</script>
@endpush
