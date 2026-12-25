@php
    $obbligati = old('doppio_fattore_ruoli', $sicurezza->doppio_fattore_ruoli);
    $acceso = (bool) old('doppio_fattore', $sicurezza->doppio_fattore_ruoli !== []);
    // Spento: proposti presidente e tesoriere
    $scelti = $obbligati !== [] ? $obbligati : ['presidente', 'tesoriere'];
@endphp
<div class="card mb-4" id="sicurezza">
    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-shield-lock me-1"></i>Sicurezza degli accessi</h5></div>
    <div class="card-body">
        <form method="POST" action="{{ route('ruoli.sicurezza') }}">
            @csrf
            @method('PUT')
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" role="switch" id="doppio_fattore" name="doppio_fattore" value="1" @checked($acceso)>
                <label class="form-check-label fw-medium" for="doppio_fattore">Doppio fattore obbligatorio</label>
            </div>
            <p class="small text-muted mb-2">Oltre alla password serve un codice letto da un'app sul telefono. Ognuno ha {{ $giorniTolleranza }} giorni da quando l'obbligo lo riguarda: riceve un'email e vede la data in ogni pagina. Dopo può solo entrare e attivarlo; anche i suoi token API e il calendario personale si fermano finché non lo fa.</p>
            <fieldset class="mb-3">
                <legend class="fs-6 fw-medium mb-1">A chi lo chiedi</legend>
                <div class="row g-1">
                    @foreach ($ruoliSicurezza as $ruolo => $etichetta)
                        <div class="col-sm-6 col-xl-4">
                            <div class="form-check py-1">
                                <input class="form-check-input" type="checkbox" name="doppio_fattore_ruoli[]" value="{{ $ruolo }}" id="fattore-{{ $ruolo }}" @checked(in_array($ruolo, $scelti, true))>
                                <label class="form-check-label" for="fattore-{{ $ruolo }}">{{ $etichetta }}@if ($ruolo === 'admin_associazione') <span class="small text-muted">(ha tutti i permessi)</span>@endif</label>
                            </div>
                        </div>
                    @endforeach
                </div>
                @error('doppio_fattore_ruoli')<div class="text-danger small">{{ $message }}</div>@enderror
            </fieldset>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="avvisa_cariche" name="avvisa_cariche" value="1" @checked(old('avvisa_cariche', $sicurezza->avvisa_cariche))>
                <label class="form-check-label" for="avvisa_cariche"><span class="fw-medium">Avvisa il presidente</span>
                    <span class="d-block small text-muted">Un'email quando nasce un nuovo amministratore o cambiano i ruoli di qualcuno. Se nessuno ha la carica di presidente va agli amministratori.</span></label>
            </div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva</button>
        </form>
    </div>
</div>
