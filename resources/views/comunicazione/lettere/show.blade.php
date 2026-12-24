@extends('layouts.app')

@section('title', $lettera->oggetto)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-envelope-paper me-2"></i>{{ $lettera->oggetto }}</h1>
    <a href="{{ route('lettere.index') }}" class="btn btn-outline-secondary">Tutte le lettere</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <h2 class="h6">Lettere</h2>
        <p class="small text-muted">Una pagina per socio, con l'indirizzo a destra per le buste con finestra.</p>
        @for ($parte = 1; $parte <= $parti; $parte++)
            <a class="btn btn-sm btn-primary mb-1" href="{{ route('lettere.pdf', [$lettera, 'parte' => $parte]) }}">{{ $parti === 1 ? 'Scarica PDF' : "Scarica parte {$parte}" }}</a>
        @endfor
    </div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <h2 class="h6">Etichette</h2>
        <form method="GET" action="{{ route('lettere.etichette', $lettera) }}" class="row g-2">
            <div class="col-12"><label class="form-label small mb-1" for="formato">Foglio</label>
                <select class="form-select form-select-sm" id="formato" name="formato">@foreach ($formati as $codice => $nome)<option value="{{ $codice }}">{{ $nome }}</option>@endforeach</select></div>
            <div class="col-12"><label class="form-label small mb-1" for="salta">Etichette già usate sul primo foglio</label>
                <input type="number" class="form-control form-control-sm" id="salta" name="salta" min="0" max="23" value="0"></div>
            {{-- Il foglio più piccolo ha 8 etichette e se ne possono saltare 23 --}}
            @if ($destinatari->count() + 23 > 8 * \App\Services\Lettere\LettereService::FOGLI_PER_PARTE)
                <div class="col-12"><label class="form-label small mb-1" for="parte">Parte</label>
                    <input type="number" class="form-control form-control-sm" id="parte" name="parte" min="1" value="1"><div class="form-text">Ogni PDF ha al massimo {{ \App\Services\Lettere\LettereService::FOGLI_PER_PARTE }} fogli.</div></div>
            @endif
            <div class="col-12"><button type="submit" class="btn btn-sm btn-primary">Scarica etichette</button></div>
        </form>
    </div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <h2 class="h6">Consegna a mano</h2>
        <p class="small text-muted">Elenco con la colonna per la firma di chi riceve.</p>
        @for ($parte = 1; $parte <= $partiConsegna; $parte++)
            <a class="btn btn-sm btn-primary mb-1" href="{{ route('lettere.consegna', [$lettera, 'parte' => $parte]) }}">{{ $partiConsegna === 1 ? 'Scarica elenco' : "Scarica parte {$parte}" }}</a>
        @endfor
    </div></div></div>
</div>

@if ($senzaIndirizzo->isNotEmpty())
    <div class="alert alert-warning">
        Senza indirizzo completo, quindi senza etichetta:
        @foreach ($senzaIndirizzo->take(30) as $d)<a href="{{ route('soci.show', $d->socio) }}">{{ $d->socio->cognome }} {{ $d->socio->nome }}</a>@unless ($loop->last), @endunless @endforeach
        @if ($senzaIndirizzo->count() > 30) e altri {{ $senzaIndirizzo->count() - 30 }}@endif.
    </div>
@endif

<div class="card mb-4"><div class="card-header">Testo</div><div class="card-body" style="white-space: pre-line">{{ $lettera->testo }}</div></div>
<div class="card mb-4"><div class="card-header">{{ $destinatari->count() === 1 ? '1 destinatario' : $destinatari->count().' destinatari' }}</div>
    <div class="card-body small">@foreach ($destinatari as $d){{ $d->socio?->cognome }} {{ $d->socio?->nome }}@unless ($loop->last), @endunless @endforeach</div></div>

@can('delete', $lettera)
    <form method="POST" action="{{ route('lettere.destroy', $lettera) }}" data-conferma="Eliminare questa lettera dallo storico?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>
@endcan
@endsection
