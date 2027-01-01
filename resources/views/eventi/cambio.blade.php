@extends('layouts.app')

@section('title', 'Annulla o rinvia - '.$evento->titolo)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-calendar-x me-2"></i>Annulla o rinvia</h1>
        <p class="text-muted mb-0">{{ $evento->titolo }} &middot; {{ $evento->data_evento->format('d/m/Y H:i') }}@if ($evento->luogo) &middot; {{ $evento->luogo }} @endif</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('eventi.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Eventi</a>
        <a href="{{ route('eventi.prenotazioni.index', $evento) }}" class="btn btn-outline-primary">Prenotazioni</a>
    </div>
</div>

@if ($evento->isAnnullato())
    <div class="alert alert-danger">
        <p class="fw-semibold mb-1">Evento annullato il {{ \App\Support\OraItaliana::di($evento->annullato_at)?->format('d/m/Y H:i') }}.</p>
        <p class="mb-0">{{ $evento->avviso_cambio }}</p>
    </div>
    <p>L'evento resta sul sito con l'avviso. Per farlo di nuovo crea un evento nuovo: chi aveva prenotato ha già ricevuto l'annullo.</p>
@elseif ($evento->rinviato_at !== null)
    <div class="alert alert-warning">
        <p class="fw-semibold mb-1">Rinviato: prima era il {{ $evento->rinviato_dal?->format('d/m/Y H:i') }}.</p>
        @if (filled($evento->avviso_cambio))<p class="mb-1">{{ $evento->avviso_cambio }}</p>@endif
        <p class="mb-0">Si risponde entro il {{ $evento->rinvio_entro?->format('d/m/Y') }}. Prenotazioni senza risposta: {{ $senzaRisposta }}. Chi non risponde resta prenotato.</p>
    </div>
@endif

@if ($daRimborsare > 0)
    <p class="alert alert-info">Rimborsi ancora da fare per questo evento: {{ $daRimborsare }}.
        @can('viewAny', \App\Models\RimborsoPrenotazione::class)<a href="{{ route('rimborsi-eventi.index') }}">Apri l'elenco dei rimborsi</a>@endcan
    </p>
@endif

@if (! $ammesso && ! $evento->isAnnullato())
    <p class="alert alert-secondary">L'evento è finito da più di {{ \App\Services\Prenotazioni\PrenotazioneService::GIORNI_CAMBIO_EVENTO }} giorni: non si può più annullare né rinviare.</p>
@endif

@if ($ammesso)
    <ul class="list-unstyled mb-4">
        <li><strong>{{ $aperte }}</strong> {{ $aperte === 1 ? 'prenotazione aperta' : 'prenotazioni aperte' }}@if ($versato > 0), con <strong>€ {{ number_format($versato, 2, ',', '.') }}</strong> già versati @endif</li>
        <li><strong>{{ $soci }}</strong> {{ $evento->corso_id !== null ? 'soci che frequentano il corso' : 'soci fra i partecipanti, senza prenotazione' }}</li>
        @if ($turni > 0)<li><strong>{{ $turni }}</strong> {{ $turni === 1 ? 'turno di volontari collegato' : 'turni di volontari collegati' }}: avvisa tu i volontari e sposta o elimina i turni</li>@endif
    </ul>
    @if ($evento->isInSerie() || $evento->corso_id !== null)
        <p class="alert alert-info">Vale solo per questa data. Le altre {{ $evento->corso_id !== null ? 'lezioni del corso' : 'date della serie' }} non cambiano: per annullarne più di una apri ognuna. La modifica di tutta la serie non tocca l'annullo né la data.</p>
    @endif

    <div class="row g-4">
        <div class="col-lg-6">
            <form method="POST" action="{{ route('eventi.cambio.rinvia', $evento) }}" class="card h-100"
                  data-conferma="Rinviare l'evento e avvisare chi ha prenotato?">
                @csrf
                <div class="card-header bg-white"><h2 class="h5 mb-0">Rinvia a un'altra data</h2></div>
                <div class="card-body">
                    <p class="text-muted">Le prenotazioni restano valide. Ognuno riceve un link personale per confermare o rinunciare; chi rinuncia finisce fra i rimborsi.</p>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="nuova_data">Nuova data e ora *</label>
                            <input type="datetime-local" class="form-control @error('nuova_data') is-invalid @enderror" id="nuova_data" name="nuova_data" required value="{{ old('nuova_data') }}">
                            @error('nuova_data')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="nuova_fine">Fine</label>
                            <input type="datetime-local" class="form-control @error('nuova_fine') is-invalid @enderror" id="nuova_fine" name="nuova_fine" value="{{ old('nuova_fine') }}">
                            @error('nuova_fine')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            @if ($evento->data_fine)<div class="form-text">Ora finisce il {{ $evento->data_fine->format('d/m/Y H:i') }}. Se la lasci vuota resta la stessa durata.</div>@endif
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="entro">Rispondere entro il *</label>
                            <input type="date" class="form-control @error('entro') is-invalid @enderror" id="entro" name="entro" required value="{{ old('entro') }}">
                            @error('entro')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="messaggio">Messaggio</label>
                            <textarea class="form-control @error('messaggio') is-invalid @enderror" id="messaggio" name="messaggio" rows="2" maxlength="500">{{ old('messaggio') }}</textarea>
                            @error('messaggio')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Si legge sul sito e nelle email.</div>
                        </div>
                        <div class="col-12 form-check ms-2">
                            <input type="hidden" name="avvisa" value="0">
                            <input type="checkbox" class="form-check-input" id="avvisa_rinvio" name="avvisa" value="1" checked>
                            <label class="form-check-label" for="avvisa_rinvio">Avvisa anche i soci senza prenotazione ({{ $soci }})</label>
                        </div>
                    </div>
                </div>
                <div class="card-footer bg-white"><button type="submit" class="btn btn-primary">Rinvia l'evento</button></div>
            </form>
        </div>
        <div class="col-lg-6">
            <form method="POST" action="{{ route('eventi.cambio.annulla', $evento) }}" class="card h-100"
                  data-conferma="Annullare l'evento? Le prenotazioni vengono annullate e non si torna indietro.">
                @csrf
                <div class="card-header bg-white"><h2 class="h5 mb-0">Annulla l'evento</h2></div>
                <div class="card-body">
                    <p class="text-muted">L'evento resta sul sito con l'avviso. Le prenotazioni si annullano, i biglietti non valgono più e ciò che era stato pagato va nell'elenco dei rimborsi da fare.@if ($evento->corso_id !== null) Gli ingressi già scalati dai carnet tornano ai soci.@endif</p>
                    <label class="form-label" for="motivo_annullo">Motivo *</label>
                    <textarea class="form-control @error('motivo_annullo') is-invalid @enderror" id="motivo_annullo" name="motivo_annullo" rows="2" maxlength="300" required>{{ old('motivo_annullo') }}</textarea>
                    @error('motivo_annullo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Si legge sul sito e nelle email.</div>
                    <div class="form-check mt-3">
                        <input type="hidden" name="avvisa" value="0">
                        <input type="checkbox" class="form-check-input" id="avvisa_annullo" name="avvisa" value="1" checked>
                        <label class="form-check-label" for="avvisa_annullo">Avvisa anche i soci senza prenotazione ({{ $soci }})</label>
                    </div>
                </div>
                <div class="card-footer bg-white"><button type="submit" class="btn btn-danger">Annulla l'evento</button></div>
            </form>
        </div>
    </div>
@endif
@endsection
