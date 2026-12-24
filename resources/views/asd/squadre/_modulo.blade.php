{{-- Modulo della convocazione, nel gestionale e in area soci --}}
<form method="POST" action="{{ $azione }}" class="card mb-3">
    @csrf
    @if ($convocazione)@method('PUT')@endif
    <div class="card-body row g-3">
        <div class="col-md-6"><label class="form-label" for="gara-titolo">Gara</label><input type="text" class="form-control @error('titolo') is-invalid @enderror" id="gara-titolo" name="titolo" maxlength="150" required placeholder="Contro chi, o quale torneo" value="{{ old('titolo', $convocazione?->titolo) }}">@error('titolo')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-md-6"><label class="form-label" for="gara-luogo">Luogo</label><input type="text" class="form-control" id="gara-luogo" name="luogo" maxlength="255" value="{{ old('luogo', $convocazione?->luogo) }}"></div>
        <div class="col-md-4"><label class="form-label" for="gara-inizio">Inizio</label><input type="datetime-local" class="form-control @error('inizio') is-invalid @enderror" id="gara-inizio" name="inizio" required value="{{ old('inizio', $convocazione?->inizio->format('Y-m-d\TH:i')) }}">@error('inizio')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-md-4"><label class="form-label" for="gara-ritrovo">Ritrovo</label><input type="datetime-local" class="form-control @error('ritrovo') is-invalid @enderror" id="gara-ritrovo" name="ritrovo" value="{{ old('ritrovo', $convocazione?->ritrovo?->format('Y-m-d\TH:i')) }}">@error('ritrovo')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-md-4"><label class="form-label" for="gara-entro">Rispondere entro</label><input type="date" class="form-control @error('rispondi_entro') is-invalid @enderror" id="gara-entro" name="rispondi_entro" required value="{{ old('rispondi_entro', $convocazione?->rispondi_entro->format('Y-m-d')) }}">@error('rispondi_entro')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-12"><label class="form-label" for="gara-note">Note per i convocati</label><textarea class="form-control" id="gara-note" name="note" rows="2" maxlength="2000">{{ old('note', $convocazione?->note) }}</textarea></div>
        <fieldset class="col-12">
            <legend class="form-label fs-6">{{ $convocazione ? 'Aggiungi convocati' : 'Convocati' }}</legend>
            @foreach ($atleti->whereNotIn('socio_id', $gia) as $membro)
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="atleta-{{ $membro->socio_id }}" name="soci[]" value="{{ $membro->socio_id }}" @checked(in_array($membro->socio_id, old('soci', []), true))>
                    <label class="form-check-label" for="atleta-{{ $membro->socio_id }}">{{ $membro->socio->cognome }} {{ $membro->socio->nome }}{{ $membro->maglia !== null ? ' ('.$membro->maglia.')' : '' }} @foreach ($avvisi[$membro->socio_id] ?? [] as $avviso)<span class="badge text-bg-warning">{{ $avviso }}</span> @endforeach</label>
                </div>
            @endforeach
        </fieldset>
        <div class="col-12"><button type="submit" class="btn btn-primary">{{ $convocazione ? 'Salva' : 'Manda la convocazione' }}</button>@if ($convocazione)<p class="small text-muted mt-2 mb-0">Se cambi orario, ritrovo o luogo, chi ha già risposto dovrà rispondere di nuovo.</p>@endif</div>
    </div>
</form>
