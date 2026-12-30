@extends('layouts.app')

@section('title', $richiesta->oggetto)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0 text-break">{{ $richiesta->oggetto }}</h1>
    <div class="d-flex flex-wrap gap-2">
        @if ($richiesta->socio) @can('view', $richiesta->socio) <a href="{{ route('soci.show', $richiesta->socio) }}" class="btn btn-outline-primary">Scheda del socio</a> @endcan @endif
        <a href="{{ route('segreteria.index') }}" class="btn btn-outline-secondary">Torna alle richieste</a>
    </div>
</div>
<p>
    <strong>{{ $richiesta->richiedente }}</strong> · {{ \App\Models\RichiestaSegreteria::ARGOMENTI[$richiesta->argomento] ?? $richiesta->argomento }}
    <span class="badge text-bg-{{ $richiesta->stato === 'nuova' ? 'primary' : 'secondary' }}">{{ \App\Models\RichiestaSegreteria::STATI[$richiesta->stato] ?? $richiesta->stato }}</span>
</p>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card mb-4"><div class="card-body">
            @foreach ($richiesta->messaggi as $m)
                <div class="border-start border-3 ps-3 mb-3 {{ $m->dalla_segreteria ? 'border-primary' : 'border-secondary' }}">
                    <div class="text-muted">{{ $m->autore }}@if ($m->dalla_segreteria && $m->autore !== 'Segreteria') (segreteria)@endif · {{ $m->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</div>
                    <div class="text-break">{!! nl2br(e($m->testo)) !!}</div>
                    @if ($file = $m->allegato())
                        <a href="{{ route('segreteria.file', [$richiesta, $m->id]) }}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($file) }}</a>
                    @endif
                </div>
            @endforeach
        </div></div>
        @can('update', $richiesta)
        <div class="card mb-4"><div class="card-body">
            <h2 class="h5">Rispondi</h2>
            <form method="POST" action="{{ route('segreteria.rispondi', $richiesta) }}" enctype="multipart/form-data">
                @csrf
                <label class="form-label" for="testo">Risposta</label>
                <textarea class="form-control @error('testo') is-invalid @enderror" id="testo" name="testo" rows="5" maxlength="5000" required>{{ old('testo') }}</textarea>
                @error('testo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text mb-3">Chi ha scritto la legge nella sua area e per email. Non vede il tuo nome: la firma è «Segreteria».</div>
                <label class="form-label" for="file">Allegato (facoltativo)</label>
                <input type="file" class="form-control @error('file') is-invalid @enderror" id="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.odt">
                @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Fino a 10 MB. Si apre dall'area del socio, non è nell'email.</div>
                <div class="form-check my-3">
                    <input class="form-check-input" type="checkbox" id="chiudi" name="chiudi" value="1" @checked(old('chiudi'))>
                    <label class="form-check-label" for="chiudi">Chiudi la richiesta dopo questa risposta</label>
                </div>
                <button type="submit" class="btn btn-primary">Invia</button>
            </form>
        </div></div>
        @endcan
    </div>
    <div class="col-lg-4">
        @can('update', $richiesta)
        <div class="card mb-4"><div class="card-body">
            <form method="POST" action="{{ route('segreteria.update', $richiesta) }}" class="mb-3">
                @csrf
                @method('PUT')
                <label class="form-label" for="assegnata_a">Se ne occupa</label>
                <select class="form-select mb-2" id="assegnata_a" name="assegnata_a">
                    <option value="">Nessuno in particolare</option>
                    @foreach ($incaricabili as $u)<option value="{{ $u->id }}" @selected($richiesta->assegnata_a === $u->id)>{{ $u->nome_completo }}</option>@endforeach
                </select>
                <button type="submit" class="btn btn-outline-primary">Affida</button>
            </form>
            <form method="POST" action="{{ route('segreteria.update', $richiesta) }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="chiusa" value="{{ $richiesta->stato === 'chiusa' ? 0 : 1 }}">
                <button type="submit" class="btn btn-outline-secondary">{{ $richiesta->stato === 'chiusa' ? 'Riapri' : 'Chiudi senza rispondere' }}</button>
            </form>
        </div></div>
        @endcan
        @can('delete', $richiesta)
        <form method="POST" action="{{ route('segreteria.destroy', $richiesta) }}" data-conferma="Eliminare la richiesta con tutti i messaggi e gli allegati?">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-danger">Elimina</button>
        </form>
        @endcan
    </div>
</div>
@endsection
