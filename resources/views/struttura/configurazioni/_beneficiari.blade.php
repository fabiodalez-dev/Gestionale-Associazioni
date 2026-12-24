@php $regole = $associazione->impostazioni(\App\Settings\BeneficiariSettings::class); @endphp
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-box2-heart me-2"></i>Beneficiari e servizi</span>
        <span class="badge {{ $regole->attivo ? 'bg-success' : 'bg-secondary' }}">{{ $regole->attivo ? 'Attivi' : 'Spenti' }}</span>
    </div>
    <div class="card-body">
        <p class="text-muted">Per chi aiuta persone che non sono socie: pacchi alimentari, trasporti, doposcuola, sportello. Prima di accendere chiedi a chi segue la privacy: servono un'informativa per queste persone e una voce nel registro dei trattamenti. All'inizio le schede le vede solo l'amministratore. Agli altri dai un ruolo: «Referente dei beneficiari» per le schede, «Addetto ai servizi» per chi consegna e vede solo il codice.</p>
        <form method="POST" action="{{ route('configurazioni.beneficiari') }}">
            @csrf
            <div class="form-check form-switch mb-2">
                <input type="hidden" name="attivo" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="beneficiari_attivo" name="attivo" value="1" @checked($regole->attivo)>
                <label class="form-check-label" for="beneficiari_attivo">Attiva beneficiari e servizi</label>
            </div>
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="solo_codice" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="beneficiari_solo_codice" name="solo_codice" value="1" @checked($regole->solo_codice) aria-describedby="beneficiari_solo_codice_aiuto">
                <label class="form-check-label" for="beneficiari_solo_codice">Usa solo i codici, senza nomi</label>
                <div class="form-text" id="beneficiari_solo_codice_aiuto">Chi è B-0001 lo sai tu, su un elenco tenuto fuori dal gestionale.</div>
            </div>
            <button type="submit" class="btn btn-primary">Salva</button>
        </form>
    </div>
</div>
