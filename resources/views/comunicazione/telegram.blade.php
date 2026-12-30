@extends('layouts.app')

@section('title', 'Invia sul canale Telegram')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0"><i class="bi bi-telegram me-2"></i>Invia sul canale Telegram</h1>
    <a href="{{ $indietro }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Indietro</a>
</div>

<div class="card" style="max-width: 44rem">
    <div class="card-body">
        @if ($elemento->telegram_inviato_at !== null)
            <div class="alert alert-warning">Già inviato il {{ $elemento->telegram_inviato_at->timezone(\App\Support\OraItaliana::FUSO)->format('d/m/Y H:i') }}. Inviandolo di nuovo chi segue il canale riceve un secondo messaggio.</div>
        @endif
        <p>Il messaggio arriva a chi segue <strong>{{ $canale }}</strong>. Controlla che non ci siano dati di persone.</p>
        <div class="border rounded p-3 mb-3 bg-body-tertiary text-break" style="white-space: pre-wrap" id="anteprima-telegram">{{ $testo }}</div>
        <form method="POST" action="{{ $azione }}">
            @csrf
            <input type="hidden" name="versione" value="{{ $versione }}">
            @if ($elemento->telegram_inviato_at !== null)
                <div class="form-check mb-3">
                    <input class="form-check-input @error('di_nuovo') is-invalid @enderror" type="checkbox" id="di_nuovo" name="di_nuovo" value="1" required>
                    <label class="form-check-label" for="di_nuovo">Voglio inviarlo di nuovo</label>
                    @error('di_nuovo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            @endif
            @if ($immagine !== null)
                <div class="mb-3">
                    <img src="{{ $immagine }}" alt="Immagine da allegare" class="img-fluid rounded border mb-2" style="max-height: 18rem">
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="immagine" name="immagine" value="1"><label class="form-check-label" for="immagine">Allega l'immagine al messaggio</label></div>
                    @if ($didascalia !== $testo)
                        <div class="form-text">Con l'immagine il testo si accorcia, perché Telegram ammette 1024 caratteri. Parte questo:</div>
                        <div class="border rounded p-3 mt-1 bg-body-tertiary text-break small" style="white-space: pre-wrap" id="didascalia-telegram">{{ $didascalia }}</div>
                    @endif
                </div>
            @endif
            <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i>Invia nel canale</button>
        </form>
    </div>
</div>
@endsection
