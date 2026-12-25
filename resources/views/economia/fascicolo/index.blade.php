@extends('layouts.app')

@section('title', 'Fascicolo dell\'esercizio')

@php($attiva = $utente->two_factor_secret !== null && $utente->two_factor_confirmed_at !== null)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0"><i class="bi bi-archive me-2"></i>Fascicolo dell'esercizio</h1>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuovo fascicolo</h2>
    <p>Uno ZIP con quello che serve a chi controlla i conti: prima nota, rendiconto, movimenti di conti e casse, righe della banca, fatture emesse e ricevute{{ in_array('compensi', $vede, true) ? ', compensi' : '' }} e tutti i giustificativi.</p>
    @unless (in_array('compensi', $vede, true))<p class="text-muted">I compensi non ci saranno, perché non hai il permesso di vederli.</p>@endunless
    @unless (in_array('recapiti', $vede, true))<p class="text-muted">Negli elenchi non ci saranno codici fiscali e indirizzi delle persone. I giustificativi sono i documenti originali.</p>@endunless
    @if ($attiva)
        <form method="POST" action="{{ route('fascicolo.store') }}">
            @csrf
            <div class="row g-2 mb-2">
                <div class="col-md-6"><label class="form-label" for="anno">Esercizio</label><select class="form-select" id="anno" name="anno">@foreach ($esercizi as $anno)<option value="{{ $anno }}" @selected((int) old('anno', $esercizi[1]) === $anno)>{{ $calendario->etichetta($anno) }}{{ $calendario->finito($anno) ? '' : ' (non ancora finito)' }}</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label" for="modello">Rendiconto</label><select class="form-select" id="modello" name="modello"><option value="D" @selected(old('modello') !== 'E')>Modello D</option><option value="E" @selected(old('modello') === 'E')>Modello E</option></select></div>
            </div>
            @include('struttura.esportazione._conferma', ['id' => 'nuovo'])
            <button type="submit" class="btn btn-primary mt-3">Prepara il fascicolo</button>
        </form>
    @else
        <div class="alert alert-warning mb-0">Per chiedere il fascicolo serve la verifica in due passaggi: <a href="{{ route('profile.show') }}">attivala dal tuo profilo</a>.</div>
    @endif
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Fascicoli chiesti</h2>
    @forelse ($fascicoli as $f)
        <div class="border-bottom py-3">
            <div><strong>{{ $calendario->etichetta((int) $f->anno) }}</strong>, chiesto il {{ $f->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }} da {{ $f->richiesta_da }}: {{ \App\Models\Esportazione::STATI[$f->stato] ?? $f->stato }} @if ($f->scaricabile()) fino al {{ $f->scade_il->timezone('Europe/Rome')->format('d/m/Y H:i') }} @endif</div>
            @if ($f->scaricabile() && $f->utente_id === $utente->id && $attiva)
                <form method="POST" action="{{ route('fascicolo.scarica', $f) }}" class="mt-2">
                    @csrf
                    @include('struttura.esportazione._conferma', ['id' => $f->id])
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        @foreach ($f->parti ?? [] as $i => $parte)
                            <button type="submit" name="parte" value="{{ $i + 1 }}" class="btn btn-outline-primary">Scarica {{ count($f->parti) > 1 ? 'la parte '.($i + 1) : '' }} ({{ \Illuminate\Support\Number::fileSize($parte['byte']) }})</button>
                        @endforeach
                    </div>
                </form>
            @endif
        </div>
    @empty
        <p class="text-muted mb-0">Nessuno.</p>
    @endforelse
</div></div>
@endsection
