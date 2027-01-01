{{-- Allegati di un modello con HaAllegati: $tipo (chiave di AllegatiController::TIPI), $modello --}}
@php
    $allegati = $modello->getMedia(\App\Models\Verbale::COLLEZIONE_ALLEGATI);
    // Gli allegati di un verbale firmato fanno parte di ciò che è stato firmato
    $bloccati = $modello instanceof \App\Models\Verbale && $modello->firmato();
@endphp
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-paperclip me-1"></i>Allegati</span>
        <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $allegati->count() }}</span>
    </div>
    @if ($allegati->isEmpty())
        <div class="card-body text-muted small">Nessun allegato.</div>
    @else
        <ul class="list-group list-group-flush">
            @foreach ($allegati as $allegato)
                <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                    <a href="{{ route('allegati.download', [$tipo, $modello->getKey(), $allegato->id]) }}" class="text-break">
                        <i class="bi bi-file-earmark me-1"></i>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($allegato) }}
                    </a>
                    <span class="d-flex align-items-center gap-2 text-nowrap">
                        <span class="small text-muted">{{ $allegato->human_readable_size }} · {{ \App\Support\OraItaliana::di($allegato->created_at)?->format('d/m/Y') }}</span>
                        @if ($modello instanceof \App\Models\Riunione && $modello->isAssemblea() && $allegato->mime_type === 'application/pdf' && auth()->user()?->can('update', $modello))
                            @php $visibile = $allegato->getCustomProperty(\App\Models\Riunione::PER_I_PARTECIPANTI) === true; @endphp
                            <form method="POST" action="{{ route('riunioni.documenti.mostra', [$modello, $allegato->id]) }}" @unless ($visibile) data-conferma="Mostrare questo documento a tutti i convocati in area soci?" @endunless>
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="visibile" value="{{ $visibile ? 0 : 1 }}">
                                <button class="btn btn-sm btn-outline-{{ $visibile ? 'success' : 'secondary' }}"><i class="bi bi-{{ $visibile ? 'eye' : 'eye-slash' }} me-1"></i>{{ $visibile ? 'Lo vedono i convocati' : 'Mostra ai convocati' }}</button>
                            </form>
                        @endif
                        @if (! $bloccati && ! \App\Http\Controllers\AllegatiController::daConservare($allegato) && auth()->user()?->can('update', $modello))
                            <form method="POST" action="{{ route('allegati.destroy', [$tipo, $modello->getKey(), $allegato->id]) }}" data-conferma="Eliminare questo allegato?">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i><span class="visually-hidden">Elimina {{ \App\Http\Controllers\AllegatiController::nomeAllegato($allegato) }}</span></button>
                            </form>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($bloccati)
        <div class="card-footer small"><i class="bi bi-lock me-1"></i>Il verbale è firmato: gli allegati non si cambiano. Per farlo, riapri il verbale.</div>
    @elseif (auth()->user()?->can('update', $modello))
        <div class="card-footer">
            <form method="POST" action="{{ route('allegati.store', [$tipo, $modello->getKey()]) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-start">
                @csrf
                <div class="flex-grow-1">
                    <label for="allegato-file" class="visually-hidden">File da allegare</label>
                    <input type="file" name="file" id="allegato-file" class="form-control form-control-sm @error('file') is-invalid @enderror" required>
                    @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @include('partials.scatta-foto', ['per' => 'allegato-file'])
                    <div class="form-text">PDF, documenti, fogli di calcolo, immagini, email (.eml) o ZIP, fino a 20 MB.</div>
                </div>
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-upload me-1"></i>Carica</button>
            </form>
        </div>
    @endif
</div>
