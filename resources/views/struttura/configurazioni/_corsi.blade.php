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
