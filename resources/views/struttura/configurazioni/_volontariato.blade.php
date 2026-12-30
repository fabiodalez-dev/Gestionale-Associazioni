@php $regole = $associazione->impostazioni(\App\Settings\VolontariatoSettings::class); @endphp
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-arrow-left-right me-2"></i>Sostituzioni dei turni</span>
        <span class="badge {{ $regole->sostituti ? 'bg-success' : 'bg-secondary' }}">{{ $regole->sostituti ? 'Attive' : 'Spente' }}</span>
    </div>
    <div class="card-body">
        <p class="text-muted">Dall'area soci un volontario può cercare chi prenda il suo turno, o scambiarlo con un altro. Gli avvisi vanno solo a chi ha la stessa mansione, le abilitazioni richieste e quel giorno è disponibile. Gli altri vedono il turno e il nome di chi lo lascia.</p>
        <form method="POST" action="{{ route('configurazioni.volontariato') }}">
            @csrf
            <div class="form-check form-switch mb-2">
                <input type="hidden" name="sostituti" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="sostituti" name="sostituti" value="1" @checked($regole->sostituti)>
                <label class="form-check-label" for="sostituti">I volontari possono cercare un sostituto</label>
            </div>
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="approva_sostituti" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="approva_sostituti" name="approva_sostituti" value="1" @checked($regole->approva_sostituti) aria-describedby="approva_sostituti_aiuto">
                <label class="form-check-label" for="approva_sostituti">Ogni passaggio aspetta il mio ok</label>
                <div class="form-text" id="approva_sostituti_aiuto">Se è spento il turno passa subito e tu ricevi un avviso. Per le mansioni che chiedono un'abilitazione il tuo ok serve sempre.</div>
            </div>
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="copertura_turni" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="copertura_turni" name="copertura_turni" value="1" @checked($regole->copertura_turni) aria-describedby="copertura_turni_aiuto">
                <label class="form-check-label" for="copertura_turni">I turni nuovi confermano da soli solo chi è nel registro dei volontari</label>
                <div class="form-text" id="copertura_turni_aiuto">È la scelta di partenza: si cambia in ogni turno.</div>
            </div>
            <button type="submit" class="btn btn-primary">Salva</button>
        </form>
    </div>
</div>
