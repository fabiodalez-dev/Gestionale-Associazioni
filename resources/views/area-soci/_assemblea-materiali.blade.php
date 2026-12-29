{{-- Videoconferenza e documenti di un'assemblea, solo per chi è convocato: $riunione --}}
@if ($riunione->collegamentoRemoto() !== null)
    <p><a href="{{ $riunione->collegamentoRemoto() }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" class="btn btn-outline-primary btn-sm"><i class="bi bi-camera-video me-1"></i>Entra nella videoconferenza</a> <span class="small text-muted">Il collegamento è per i convocati: non girarlo ad altri.</span></p>
@endif
@if ($riunione->documentiPartecipanti()->isNotEmpty())
    <h6>Documenti</h6>
    <ul class="list-unstyled mb-3">
        @foreach ($riunione->documentiPartecipanti() as $documento)
            <li><a href="{{ route('area-soci.assemblee.documento', [$riunione, $documento->id]) }}" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf me-1"></i>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($documento) }}</a></li>
        @endforeach
    </ul>
@endif
