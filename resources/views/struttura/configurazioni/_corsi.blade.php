@php $asd = $associazione->asd(); $corsiAccesi = $associazione->corsi() !== null; @endphp
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-calendar2-week me-2"></i>Corsi e laboratori</span>
        <span class="badge {{ $corsiAccesi ? 'bg-success' : 'bg-secondary' }}">{{ $corsiAccesi ? 'Attivi' : 'Spenti' }}</span>
    </div>
    <div class="card-body">
        @if ($asd->attiva)
            <p class="mb-0">I corsi sono già accesi con la modalità ASD/SSD. Le loro opzioni sono in <a href="{{ route('configurazioni.index', ['section' => 'asd']) }}">Modalità ASD/SSD</a>.</p>
        @else
            <p class="text-muted">Per corsi di lingua, musica, teatro o cucina: iscritti e lezioni, piani e rate, carnet di ingressi, docenti e compensi. Non porta certificati medici né tesseramenti sportivi. Se spegni, i dati restano.</p>
            <form method="POST" action="{{ route('configurazioni.corsi') }}">
                @csrf
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="attivi" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="corsi_attivi" name="attivi" value="1" @checked(old('attivi', $corsiAccesi))>
                    <label class="form-check-label" for="corsi_attivi">Attiva corsi e laboratori</label>
                </div>
                <h3 class="h6">Carnet di ingressi</h3>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="corsi_carnet">Lezione senza ingressi</label>
                        <select class="form-select @error('carnet_senza_ingressi') is-invalid @enderror" id="corsi_carnet" name="carnet_senza_ingressi">
                            @foreach (\App\Settings\AsdSettings::MODALITA_CARNET as $valore => $etichetta)
                                <option value="{{ $valore }}" @selected(old('carnet_senza_ingressi', $asd->carnet_senza_ingressi) === $valore)>{{ $etichetta }}</option>
                            @endforeach
                        </select>
                        @error('carnet_senza_ingressi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6 d-flex align-items-end">
                        <div class="form-check form-switch">
                            <input type="hidden" name="carnet_scala_al_kiosk" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" id="corsi_kiosk" name="carnet_scala_al_kiosk" value="1" @checked(old('carnet_scala_al_kiosk', $asd->carnet_scala_al_kiosk))>
                            <label class="form-check-label" for="corsi_kiosk">Anche le presenze in sede scalano un ingresso</label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="corsi_soglia">In esaurimento con al massimo (ingressi)</label>
                        <input type="number" class="form-control @error('carnet_soglia_avviso') is-invalid @enderror" id="corsi_soglia" name="carnet_soglia_avviso" min="0" max="100" required value="{{ old('carnet_soglia_avviso', $asd->carnet_soglia_avviso) }}">
                        @error('carnet_soglia_avviso')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="corsi_giorni">In esaurimento se scadono entro (giorni)</label>
                        <input type="number" class="form-control @error('carnet_giorni_scadenza') is-invalid @enderror" id="corsi_giorni" name="carnet_giorni_scadenza" min="0" max="{{ \App\Settings\AsdSettings::CARNET_GIORNI_SCADENZA_MASSIMI }}" required value="{{ old('carnet_giorni_scadenza', $asd->carnet_giorni_scadenza) }}">
                        @error('carnet_giorni_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Salva</button>
            </form>
        @endif
    </div>
</div>
@if ($corsiAccesi)
    <div class="card mt-3">
        <div class="card-header"><i class="bi bi-person-video3 me-2"></i>{{ \App\Support\ParolaDocente::in('Area dell\'istruttore') }}</div>
        <div class="card-body">
            <p class="text-muted">{{ \App\Support\ParolaDocente::in('Il socio collegato alla scheda di un istruttore trova in area soci «I miei corsi»: le sue lezioni, l\'appello dal telefono e le sue ore.') }} Degli iscritti vede nome, foto, stato del certificato, ingressi finiti e contatto del tutore. Fai firmare prima l'incarico al trattamento dei dati.</p>
            <form method="POST" action="{{ route('configurazioni.area-istruttori') }}">
                @csrf
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="area_istruttori" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="area_istruttori" name="area_istruttori" value="1" @checked($associazione->impostazioni(\App\Settings\CorsiSettings::class)->area_istruttori)>
                    <label class="form-check-label" for="area_istruttori">Attiva «I miei corsi» in area soci</label>
                </div>
                <button type="submit" class="btn btn-primary">Salva</button>
            </form>
        </div>
    </div>
    <div class="card mt-3">
        <div class="card-header"><i class="bi bi-shield-lock me-2"></i>Scheda dei minori</div>
        <div class="card-body">
            <p class="text-muted">Il tutore scrive e firma dal suo account allergie, contatti di emergenza e chi può ritirare il minore. {{ \App\Support\ParolaDocente::in('L\'istruttore') }} vede allergie, contatti e chi ritira, e segna entrata e uscita, solo se lo autorizzi dalla sua scheda. Nel gestionale serve il permesso «Schede riservate dei minori».</p>
            <p class="text-muted">Prima di accendere ricontrolla le tutele già registrate: i tutori potranno aprire le schede.</p>
            <p class="text-muted">Sono dati sulla salute: prima di accendere senti chi cura la privacy, aggiorna l'informativa e il registro dei trattamenti. I dati sono cifrati con la chiave dell'applicazione: se si perde, non si leggono più.</p>
            <form method="POST" action="{{ route('configurazioni.schede-minori') }}">
                @csrf
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="schede_minori" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="schede_minori" name="schede_minori" value="1" @checked($associazione->impostazioni(\App\Settings\CorsiSettings::class)->schede_minori)>
                    <label class="form-check-label" for="schede_minori">Attiva la scheda dei minori</label>
                </div>
                <button type="submit" class="btn btn-primary">Salva</button>
            </form>
        </div>
    </div>
@endif
