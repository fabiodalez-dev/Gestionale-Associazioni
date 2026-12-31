@extends('layouts.app')

@section('title', 'Nuova prenotazione - '.$evento->titolo.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-ticket-perforated me-2" aria-hidden="true"></i>Nuova prenotazione</h1>
        <p class="text-muted mb-0">{{ $evento->titolo }} &middot; {{ $evento->data_evento->format('d/m/Y H:i') }}@if ($liberi !== null) &middot; {{ $liberi }} posti liberi @endif</p>
    </div>

    <form method="POST" action="{{ route('eventi.prenotazioni.store', $evento) }}" class="card" style="max-width: 40rem;">
        @csrf
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label" for="prenotazione-socio">Socio</label>
                <select class="form-select @error('socio_id') is-invalid @enderror" id="prenotazione-socio" name="socio_id" required aria-describedby="prenotazione-socio-aiuto">
                    <option value="">Scegli…</option>
                    @foreach ($soci as $socio)
                        <option value="{{ $socio->id }}" @selected(old('socio_id') === $socio->id)>{{ $socio->cognome }} {{ $socio->nome }}{{ $socio->numero_socio ? ' (n. '.$socio->numero_socio.')' : '' }}</option>
                    @endforeach
                </select>
                @error('socio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text" id="prenotazione-socio-aiuto">Va bene anche chi non ha un account sul sito: le email arrivano all'indirizzo della sua scheda, o a quello del tutore se è minorenne.</div>
            </div>
            @if (! $tariffe->contains('extra', false))
                <div class="mb-3">
                    <label class="form-label" for="prenotazione-posti">Posti{{ (float) $evento->prezzo > 0 ? ' (€ '.number_format((float) $evento->prezzo, 2, ',', '.').' l\'uno)' : '' }}</label>
                    <input type="number" class="form-control @error('posti') is-invalid @enderror" id="prenotazione-posti" name="posti" min="1" max="{{ \App\Services\Prenotazioni\PrenotazioneService::POSTI_SEGRETERIA }}" value="{{ old('posti', 1) }}" required>
                    @error('posti')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            @endif
            @includeWhen($tariffe->isNotEmpty(), 'pubblico.eventi._scelta-tariffe', ['massimo' => \App\Services\Prenotazioni\PrenotazioneService::POSTI_SEGRETERIA, 'socio' => true])
            @if ($aPagamento)
                <div class="mb-3">
                    <label class="form-label" for="prenotazione-entro">{{ $evento->saldoEntro() === null ? 'Da pagare entro il' : 'Acconto da pagare entro il' }}</label>
                    <input type="date" class="form-control @error('entro') is-invalid @enderror" id="prenotazione-entro" name="entro" value="{{ old('entro', $termine->toDateString()) }}" min="{{ \App\Support\OraItaliana::adesso()->toDateString() }}" max="{{ $ultimo->toDateString() }}" required aria-describedby="prenotazione-entro-aiuto">
                    @error('entro')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="prenotazione-entro-aiuto">Fino a quel giorno i posti restano riservati, poi si liberano. Se ha già pagato, dopo aver salvato registra l'incasso dall'elenco.@if ($evento->saldoEntro() !== null) Il saldo va pagato entro il {{ $evento->saldoEntro()->format('d/m/Y') }}.@endif</div>
                </div>
            @endif
            @if ($evento->chiedeDati())
                <p class="small text-muted">Per il primo posto si usano i dati della scheda del socio. I nomi degli altri posti e la conferma di aver letto le condizioni vanno chiesti a parte.</p>
            @endif
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">Prenota</button>
                <a href="{{ route('eventi.prenotazioni.index', $evento) }}" class="btn btn-outline-secondary">Annulla</a>
            </div>
        </div>
    </form>
@endsection
