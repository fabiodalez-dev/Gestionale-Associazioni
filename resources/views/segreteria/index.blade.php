@extends('layouts.app')

@section('title', 'Richieste dei soci')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-chat-left-text me-2"></i>Richieste dei soci</h1>
</div>
@unless ($impostazioni->attiva)
    <div class="alert alert-info">«Scrivi alla segreteria» è spento: i soci non lo vedono. Si accende qui sotto.</div>
@endunless

<form method="GET" class="row g-2 mb-3">
    <div class="col-sm-auto">
        <label class="visually-hidden" for="filtro">Quali richieste</label>
        <select class="form-select" id="filtro" name="filtro">
            @foreach (['aperte' => 'Aperte', 'da_rispondere' => 'Da rispondere', 'mie' => 'Affidate a me', 'chiusa' => 'Chiuse'] as $codice => $nome)<option value="{{ $codice }}" @selected($filtro === $codice)>{{ $nome }}</option>@endforeach
        </select>
    </div>
    <div class="col-sm-auto">
        <label class="visually-hidden" for="argomento">Argomento</label>
        <select class="form-select" id="argomento" name="argomento">
            <option value="">Tutti gli argomenti</option>
            @foreach (\App\Models\RichiestaSegreteria::ARGOMENTI as $codice => $nome)<option value="{{ $codice }}" @selected($argomento === $codice)>{{ $nome }}</option>@endforeach
        </select>
    </div>
    <div class="col-sm-auto"><button class="btn btn-outline-primary">Mostra</button></div>
</form>

<div class="card mb-4">
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Ultimo messaggio</th><th>Chi</th><th>Oggetto</th><th>Stato</th><th>Se ne occupa</th><th></th></tr></thead>
        <tbody>
            @forelse ($richieste as $r)
                <tr>
                    <td>{{ $r->ultimo_messaggio_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}</td>
                    <td>{{ $r->richiedente }}</td>
                    <td class="text-break">{{ $r->oggetto }}<div class="text-muted small">{{ \App\Models\RichiestaSegreteria::ARGOMENTI[$r->argomento] ?? $r->argomento }}</div></td>
                    <td>
                        <span class="badge text-bg-{{ $r->stato === 'nuova' ? 'primary' : 'secondary' }}">{{ \App\Models\RichiestaSegreteria::STATI[$r->stato] ?? $r->stato }}</span>
                        @if ($r->da_rispondere) <span class="badge text-bg-warning">Da rispondere</span> @endif
                    </td>
                    <td>{{ $r->incaricato->nome_completo ?? '—' }}</td>
                    <td class="text-end"><a href="{{ route('segreteria.show', $r) }}" class="btn btn-outline-secondary">Apri</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-4">Nessuna richiesta.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if ($richieste->hasPages()) <div class="card-footer">{{ $richieste->links('pagination::bootstrap-5') }}</div> @endif
</div>

@can('impostazioni', \App\Models\RichiestaSegreteria::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    <form method="POST" action="{{ route('segreteria.impostazioni') }}">
        @csrf
        @method('PUT')
        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="attiva" name="attiva" value="1" @checked($impostazioni->attiva)>
            <label class="form-check-label" for="attiva">I soci possono scrivere alla segreteria dalla loro area</label>
        </div>
        <label class="form-label" for="istruzioni">Testo sopra il modulo</label>
        <textarea class="form-control" id="istruzioni" name="istruzioni" rows="3" maxlength="2000">{{ old('istruzioni', $impostazioni->istruzioni) }}</textarea>
        <div class="form-text mb-3">Per esempio orari e tempi di risposta.</div>
        <p class="text-muted">Di un messaggio nuovo si avvisa per email chi se ne occupa; se non è affidato a nessuno, tutti quelli che possono rispondere. Dopo quanto tempo cancellare le richieste chiuse si sceglie nelle regole di conservazione.</p>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
</div></div>
@endcan
@endsection
