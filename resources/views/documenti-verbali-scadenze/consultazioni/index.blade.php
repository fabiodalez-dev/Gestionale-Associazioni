@extends('layouts.app')

@section('title', 'Consultazione dei libri sociali')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-journal-bookmark me-2"></i>Consultazione dei libri sociali</h1>
</div>
<p class="text-muted">I soci chiedono dalla loro area di vedere un libro sociale. Qui rispondi con un appuntamento o, per i verbali, con una copia a tempo. I documenti e i verbali di assemblea che i soci leggono da soli si scelgono in Documenti e in Verbali.</p>

<div class="card mb-4">
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Ricevuta</th><th>Chi</th><th>Libro</th><th>Stato</th><th></th></tr></thead>
        <tbody>
            @forelse ($richieste as $r)
                <tr>
                    <td>{{ $r->created_at?->timezone('Europe/Rome')->format('d/m/Y') }}</td>
                    <td>{{ $r->richiedente }}</td>
                    <td>{{ $libri[$r->libro] ?? $r->libro }}</td>
                    <td>
                        @if ($r->chiusa_il !== null)
                            {{ $esiti[$r->esito] ?? 'Chiusa' }}@if ($r->appuntamento_il) del {{ $r->appuntamento_il->format('d/m/Y H:i') }}@elseif ($r->copia_scade_il) {{ $r->copia_scade_il->isPast() ? 'scaduta il' : 'fino al' }} {{ $r->copia_scade_il->timezone('Europe/Rome')->format('d/m/Y') }}@endif
                        @elseif ($r->entro_il === null)
                            <span class="badge text-bg-warning">Da rispondere</span>
                        @elseif ($r->entro_il->isPast() && ! $r->entro_il->isToday())
                            <span class="badge text-bg-danger">In ritardo: entro il {{ $r->entro_il->format('d/m/Y') }}</span>
                        @else
                            <span class="badge text-bg-warning">Entro il {{ $r->entro_il->format('d/m/Y') }}</span>
                        @endif
                    </td>
                    <td class="text-end"><a href="{{ route('consultazioni.show', $r) }}" class="btn btn-outline-secondary">Apri</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Nessuna richiesta.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if ($richieste->hasPages()) <div class="card-footer">{{ $richieste->links('pagination::bootstrap-5') }}</div> @endif
</div>

@can('impostazioni', \App\Models\RichiestaConsultazione::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    <form method="POST" action="{{ route('consultazioni.impostazioni') }}">
        @csrf
        @method('PUT')
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="attiva" name="attiva" value="1" @checked($errors->any() ? old('attiva') : $impostazioni->attiva)>
            <label class="form-check-label" for="attiva">I soci possono fare la richiesta dalla loro area</label>
        </div>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="giorni_risposta">Giorni per rispondere</label>
                <input type="number" class="form-control" id="giorni_risposta" name="giorni_risposta" min="1" max="365" value="{{ old('giorni_risposta', $impostazioni->giorni_risposta) }}">
                <div class="form-text">Il termine scritto nel vostro statuto o regolamento. Vuoto: nessun termine. Vale per le richieste nuove.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="giorni_copia">Giorni di validità di una copia</label>
                <input type="number" class="form-control" id="giorni_copia" name="giorni_copia" min="1" max="60" required value="{{ old('giorni_copia', $impostazioni->giorni_copia) }}">
            </div>
        </div>
        <div class="form-check my-3">
            <input class="form-check-input" type="checkbox" id="copia_ammessa" name="copia_ammessa" value="1" @checked($errors->any() ? old('copia_ammessa') : $impostazioni->copia_ammessa)>
            <label class="form-check-label" for="copia_ammessa">Per i verbali si può dare una copia a tempo, con il nome di chi l'ha chiesta. Il libro dei soci si guarda solo in sede.</label>
        </div>
        <label class="form-label" for="istruzioni">Dove e quando si consultano i libri</label>
        <textarea class="form-control mb-3" id="istruzioni" name="istruzioni" rows="3" maxlength="3000">{{ old('istruzioni', $impostazioni->istruzioni) }}</textarea>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
</div></div>
@endcan
@endsection
