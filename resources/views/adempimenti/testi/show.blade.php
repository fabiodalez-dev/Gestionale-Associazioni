@extends('layouts.app')

@section('title', $versione->titolo)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2 mb-0 text-break">{{ $versione->titolo }}</h1>
        <div class="text-muted">{{ $tipo }} · @if ($versione->numero === null) bozza @else versione {{ $versione->numero }}, in vigore dal {{ $versione->valida_dal?->format('d/m/Y') }}{{ $corrente ? '' : ($leggibile ? ' (ancora in vigore, ce n\'è una più nuova)' : ' (superata)') }} @endif</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if ($versione->numero !== null) <a href="{{ route('privacy-registri.testi.esporta', $versione) }}" class="btn btn-outline-primary">Esporta il registro</a> @endif
        <a href="{{ route('privacy-registri.testi') }}" class="btn btn-outline-secondary">Torna ai testi</a>
    </div>
</div>

@if ($versione->numero === null)
    @can('update', $versione)
    <div class="card mb-4"><div class="card-body">
        <form method="POST" action="{{ route('privacy-registri.testi.update', $versione) }}">
            @csrf
            @method('PUT')
            <div class="row g-3">
                <div class="col-md-8"><label class="form-label" for="titolo">Titolo *</label><input type="text" class="form-control" id="titolo" name="titolo" value="{{ old('titolo', $versione->titolo) }}" maxlength="200" required></div>
                <div class="col-md-4"><label class="form-label" for="valida_dal">In vigore dal</label><input type="date" class="form-control" id="valida_dal" name="valida_dal" value="{{ old('valida_dal', $versione->valida_dal?->toDateString()) }}"><div class="form-text">Vuoto: il giorno della pubblicazione.</div></div>
                <div class="col-12"><label class="form-label" for="testo">Testo</label><textarea class="form-control @error('testo') is-invalid @enderror" id="testo" name="testo" rows="16">{{ old('testo', $versione->testo) }}</textarea>@error('testo')<div class="invalid-feedback">{{ $message }}</div>@enderror<div class="form-text">Puoi usare titoli, grassetti, elenchi, link e tabelle in HTML. Per andare a capo usa &lt;p&gt; o &lt;br&gt;.</div></div>
                <div class="col-12"><label class="form-label" for="novita">Cosa cambia</label><textarea class="form-control" id="novita" name="novita" rows="3" maxlength="3000">{{ old('novita', $versione->novita) }}</textarea><div class="form-text">Poche righe per i soci, mostrate sopra il testo e nell'email.</div></div>
                <div class="col-12"><button type="submit" class="btn btn-primary">Salva bozza</button></div>
            </div>
        </form>
    </div></div>
    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">Pubblica</h2>
        <p class="text-muted">Si pubblica l'ultimo testo salvato. Dopo non si modifica più: per correggerlo si fa una versione nuova.</p>
        <form method="POST" action="{{ route('privacy-registri.testi.pubblica', $versione) }}" data-conferma="Pubblicare questa versione? Il testo non si potrà più modificare.">
            @csrf
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="chiedi_presa_visione" name="chiedi_presa_visione" value="1"><label class="form-check-label" for="chiedi_presa_visione">Chiedi la presa visione ai soci</label></div>
            @if ($puoSulSito && $versione->nonAncoraInVigore())
                <p class="text-muted">Vale da un giorno futuro: l'informativa del sito e dei moduli resta quella di oggi. Aggiornala quel giorno da Configurazioni.</p>
            @elseif ($puoSulSito)
                @if ($sitoDiverso)
                    <div class="alert alert-warning">L'informativa del sito è stata cambiata e non coincide con l'ultima versione pubblicata qui. Se la sostituisci, quelle modifiche si perdono: prima <a href="{{ route('privacy-policy.show', $versione->associazione_id) }}" target="_blank" rel="noopener">confrontala</a> con questa bozza.</div>
                @endif
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="sul_sito" name="sul_sito" value="1" @checked(! $sitoDiverso)><label class="form-check-label" for="sul_sito">Usa questo testo anche come informativa del sito e dei moduli</label></div>
            @endif
            <button type="submit" class="btn btn-primary mt-2">Pubblica</button>
        </form>
        <form method="POST" action="{{ route('privacy-registri.testi.destroy', $versione) }}" class="mt-3" data-conferma="Eliminare la bozza?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina bozza</button></form>
    </div></div>
    @else
        <div class="card mb-4"><div class="card-body text-break overflow-x-auto">{!! $versione->testo !!}</div></div>
    @endcan
@else
    <details class="card mb-4"><summary class="card-header">Leggi il testo</summary><div class="card-body text-break overflow-x-auto">@if ($versione->novita)<p><strong>Cosa cambia:</strong> {!! nl2br(e($versione->novita)) !!}</p>@endif{!! $versione->testo !!}</div></details>

    @if ($mancanti !== null)
        <div class="card mb-4"><div class="card-body">
            <h2 class="h5">Manca la conferma di {{ $mancanti->total() === 1 ? 'un socio' : $mancanti->total().' soci' }}</h2>
            @if ($mancanti->total() > 0)
                <div class="d-flex flex-wrap align-items-end gap-3 mb-3">
                    @if ($versione->avviso_inviato_at)
                        <p class="mb-0">Avviso accodato il {{ $versione->avviso_inviato_at->timezone('Europe/Rome')->format('d/m/Y') }}.
                            @if ($versione->promemoria_inviato_at) Promemoria accodato il {{ $versione->promemoria_inviato_at->timezone('Europe/Rome')->format('d/m/Y') }}.
                            @elseif ($versione->promemoria) Dopo 30 giorni parte un promemoria. @endif</p>
                        @can('avvisa', $versione)
                            <form method="POST" action="{{ route('privacy-registri.testi.avvisa', $versione) }}" data-conferma="Inviare l'email a chi non l'ha ancora ricevuta?">@csrf<button type="submit" class="btn btn-outline-primary">Avvisa chi è arrivato dopo</button></form>
                        @endcan
                    @else
                        @can('avvisa', $versione)
                            <form method="POST" action="{{ route('privacy-registri.testi.avvisa', $versione) }}" data-conferma="Inviare l'email a chi non ha ancora confermato?">
                                @csrf
                                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="ricorda" name="ricorda" value="1"><label class="form-check-label" for="ricorda">Dopo 30 giorni manda un promemoria a chi non ha confermato</label></div>
                                <button type="submit" class="btn btn-primary">Invia l'email con il link</button>
                            </form>
                        @endcan
                    @endif
                    @if (auth()->user()?->can('update', $versione) && auth()->user()->can('create', \App\Models\Lettera::class))
                        <form method="POST" action="{{ route('privacy-registri.testi.lettera', $versione) }}">@csrf<button type="submit" class="btn btn-outline-primary">Prepara la lettera per chi non riceve email</button></form>
                    @endif
                </div>
                <ul class="list-group">
                    @foreach ($mancanti as $s)
                        <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span>{{ $s->nome_completo }}@if ($s->isMinorenne()) <span class="text-muted">(conferma chi ha la tutela)</span>@endif @unless ($recapiti[$s->id]) <span class="badge text-bg-secondary">Senza email</span>@endunless</span>
                            @can('update', $versione)
                                <form method="POST" action="{{ route('privacy-registri.testi.carta', $versione) }}">@csrf<input type="hidden" name="socio_id" value="{{ $s->id }}"><button type="submit" class="btn btn-outline-secondary">Firmata su carta</button></form>
                            @endcan
                        </li>
                    @endforeach
                </ul>
                <div class="mt-3">{{ $mancanti->links() }}</div>
            @endif
        </div></div>
    @endif

    @if ($versione->chiedi_presa_visione)
    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">Conferme: {{ $prese->total() }}</h2>
        @if ($prese->isEmpty())
            <p class="text-muted mb-0">Ancora nessuna.</p>
        @else
            <ul class="list-group">
                @foreach ($prese as $p)
                    <li class="list-group-item"><span class="fw-semibold">{{ $p->socio?->nome_completo }}</span><span class="d-block text-muted">{{ $p->confermata_at->timezone('Europe/Rome')->format('d/m/Y H:i') }} · {{ $modi[$p->modo] ?? $p->modo }}@if ($p->confermata_da) · {{ $p->confermata_da }}@endif</span></li>
                @endforeach
            </ul>
            <div class="mt-3">{{ $prese->links() }}</div>
        @endif
    </div></div>
    @endif
@endif
@endsection
