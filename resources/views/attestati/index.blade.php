@extends('layouts.app')

@section('title', 'Attestati: '.$nome)

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    @if ($corso)
        <a href="{{ route('corsi.show', $attivita) }}" class="small">Torna al corso</a>
    @else
        <a href="{{ route('eventi.partecipanti.index', $attivita) }}" class="small">Partecipanti dell'evento</a>
    @endif
    <h1 class="h2"><i class="bi bi-award me-2"></i>Attestati: {{ $nome }}</h1>
    <p class="text-muted mb-0">
        @if ($corso)
            Lezioni svolte: {{ $svolti }}. L'attestato va ai soci segnati presenti almeno al numero di lezioni che scrivi qui sotto.
        @else
            L'attestato va ai soci che tra i partecipanti risultano «Confermato». Se qualcuno non è venuto, correggi l'elenco prima di rilasciarli.
        @endif
    </p>
</div>

@error('attestati')<div class="alert alert-danger">{{ $message }}</div>@enderror

<div class="card mb-4">
    <div class="card-header">Modello</div>
    <form method="POST" action="{{ route($rotte.'modello', $attivita->id) }}" class="card-body row g-3">
        @csrf @method('PUT')
        <div class="col-md-8">
            <label class="form-label" for="titolo">Titolo <span class="text-danger">*</span></label>
            <input class="form-control @error('titolo') is-invalid @enderror" id="titolo" name="titolo" maxlength="150" required value="{{ old('titolo', $modello['titolo'] ?? $nome) }}" aria-describedby="titolo_aiuto">
            @error('titolo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text" id="titolo_aiuto">Si legge anche nella verifica pubblica, insieme al nome abbreviato, alle ore e alla data.</div>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="ore">Ore</label>
            <input type="number" class="form-control @error('ore') is-invalid @enderror" id="ore" name="ore" min="0.25" max="9999" step="0.01" value="{{ old('ore', $modello['ore'] ?? '') }}">
            @error('ore')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        @if ($corso)
            <div class="col-md-4">
                <label class="form-label" for="minimo">Numero minimo di lezioni <span class="text-danger">*</span></label>
                <input type="number" class="form-control @error('minimo') is-invalid @enderror" id="minimo" name="minimo" min="1" max="1000" required value="{{ old('minimo', $modello['minimo'] ?? '') }}">
                @error('minimo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endif
        <div class="col-md-4">
            <label class="form-label" for="firmatario">Chi firma</label>
            <input class="form-control @error('firmatario') is-invalid @enderror" id="firmatario" name="firmatario" maxlength="150" value="{{ old('firmatario', $modello['firmatario'] ?? '') }}">
            @error('firmatario')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-4">
            <label class="form-label" for="ruolo">Ruolo di chi firma</label>
            <input class="form-control @error('ruolo') is-invalid @enderror" id="ruolo" name="ruolo" maxlength="100" placeholder="Il presidente" value="{{ old('ruolo', $modello['ruolo'] ?? '') }}">
            @error('ruolo')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-12">
            <label class="form-label" for="testo">Testo</label>
            <textarea class="form-control @error('testo') is-invalid @enderror" id="testo" name="testo" rows="3" maxlength="1500">{{ old('testo', $modello['testo'] ?? '') }}</textarea>
            @error('testo')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Salva il modello</button></div>
    </form>
</div>

@if ($daRilasciare !== null)
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Presenti senza attestato: {{ $daRilasciare->total() }}</span>
            @if ($daRilasciare->total() > 0)
                <form method="POST" action="{{ route($rotte.'store', $attivita->id) }}">@csrf<button type="submit" class="btn btn-primary">Rilascia a tutti ({{ $daRilasciare->total() }})</button></form>
            @endif
        </div>
        @if ($daRilasciare->isEmpty())
            <div class="card-body text-muted">{{ $svolti === 0 ? ($corso ? 'Non ci sono ancora lezioni svolte.' : ($attivita->isAnnullato() ? 'L\'evento è annullato: non ci sono attestati da rilasciare.' : 'L\'evento non è ancora finito.')) : 'Nessuno: chi risulta presente ha già il suo attestato.' }}</div>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($daRilasciare as $socio)
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                        {{ $socio->cognome }} {{ $socio->nome }}
                        <form method="POST" action="{{ route($rotte.'store', $attivita->id) }}">@csrf<input type="hidden" name="socio_id" value="{{ $socio->id }}"><button type="submit" class="btn btn-outline-primary" aria-label="Rilascia l'attestato a {{ $socio->nome_completo }}">Rilascia</button></form>
                    </li>
                @endforeach
            </ul>
            @if ($daRilasciare->hasPages())<div class="card-footer">{{ $daRilasciare->withQueryString()->links() }}</div>@endif
        @endif
    </div>
@endif

@if ($rilasciati->total() > 0)
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Attestati validi: {{ $validi }}</span>
            <div class="d-flex flex-wrap gap-2">
                @for ($g = 1; $g <= $gruppi; $g++)
                    <a href="{{ route($rotte.'pdf', [$attivita->id, 'gruppo' => $g]) }}" class="btn btn-outline-primary"><i class="bi bi-download me-1"></i>{{ $gruppi > 1 ? 'Scarica il gruppo '.$g : 'Scarica tutti' }}</a>
                @endfor
                @if ($daInviare > 0)
                    <form method="POST" action="{{ route($rotte.'invia', $attivita->id) }}" data-conferma="Mandare l'email con il link per scaricare l'attestato a chi non l'ha ancora ricevuta?">@csrf<button type="submit" class="btn btn-outline-primary"><i class="bi bi-envelope me-1"></i>Manda per email ({{ $daInviare }})</button></form>
                @endif
            </div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Socio</th><th>Titolo</th><th>Rilasciato</th><th>Stato</th><th class="text-end">Azioni</th></tr></thead>
                <tbody>
                    @foreach ($rilasciati as $attestato)
                        <tr>
                            <td>{{ $attestato->socio?->cognome }} {{ $attestato->socio?->nome }}
                                @if ($attestato->valido && ! in_array($attestato->socio_id, $ancoraPresenti, true))<div class="small text-danger">Non risulta più presente</div>@endif
                            </td>
                            <td>{{ $attestato->titolo }}</td>
                            <td>{{ \App\Support\OraItaliana::di($attestato->created_at)?->format('d/m/Y') }}</td>
                            <td>
                                @if ($attestato->valido)
                                    <span class="badge bg-success">Valido</span>
                                    @if ($attestato->inviato_il)<div class="small text-muted">Email del {{ \App\Support\OraItaliana::di($attestato->inviato_il)?->format('d/m/Y') }}</div>@endif
                                @else
                                    <span class="badge bg-secondary">Annullato il {{ \App\Support\OraItaliana::di($attestato->annullato_il)?->format('d/m/Y') }}</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @if ($attestato->valido)
                                    <div class="d-inline-flex gap-2">
                                        <a href="{{ route($rotte.'scarica', [$attivita->id, $attestato->id]) }}" class="btn btn-outline-primary" aria-label="Scarica l'attestato di {{ $attestato->socio?->nome_completo }}"><i class="bi bi-file-earmark-pdf"></i></a>
                                        <form method="POST" action="{{ route($rotte.'destroy', [$attivita->id, $attestato->id]) }}" data-conferma="Annullare questo attestato? Chi controlla il codice lo vedrà annullato.">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger" aria-label="Annulla l'attestato di {{ $attestato->socio?->nome_completo }}"><i class="bi bi-x-lg"></i></button></form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($rilasciati->hasPages())<div class="card-footer">{{ $rilasciati->withQueryString()->links() }}</div>@endif
    </div>
@endif
@endsection
