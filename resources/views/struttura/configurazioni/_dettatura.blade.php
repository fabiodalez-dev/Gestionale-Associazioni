@php $dettaturaAttiva = $associazione->impostazioni(\App\Settings\DettaturaSettings::class)->attiva; @endphp
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-mic me-2"></i>Dettatura vocale</span>
        <span class="badge {{ $dettaturaAttiva ? 'bg-success' : 'bg-secondary' }}">{{ $dettaturaAttiva ? 'Attiva' : 'Spenta' }}</span>
    </div>
    <div class="card-body">
        <p>Sotto alcuni testi lunghi compare il pulsante «Detta»: si parla e il testo si scrive da solo. Vale per verbali, comunicazioni via email, annunci e lettere, mai per le schede delle persone, i dati sulla salute e le segnalazioni.</p>
        <p><strong>L'audio resta sul dispositivo.</strong> La voce la trascrive il browser, senza mandarla a nessuno. Se non può farlo lì, la dettatura non parte e si scrive da tastiera.</p>
        <p>Serve un computer con Chrome dalla versione 139 o Firefox dalla 160. La prima volta il browser può scaricare il pacchetto dell'italiano. Su telefoni, tablet e Safari non funziona; Edge la sta ancora provando. Dove non funziona il pulsante non compare.</p>
        <p class="text-muted">All'inizio la usa solo l'amministratore. Agli altri dai il ruolo «Dettatura vocale» in <a href="{{ route('ruoli.index') }}">Ruoli e permessi</a>, insieme a quello che hanno già.</p>
        <form method="POST" action="{{ route('configurazioni.dettatura') }}">
            @csrf
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="dettatura_attiva" name="attiva" value="1" @checked($dettaturaAttiva)>
                <label class="form-check-label" for="dettatura_attiva">Attiva la dettatura vocale</label>
            </div>
            <button type="submit" class="btn btn-primary">Salva</button>
        </form>
    </div>
</div>
