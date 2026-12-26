{{-- Caselle per scegliere delle associazioni. Parametri: id (unico nella pagina), associazioni, scelte (elenco di id) --}}
<div data-scelta>
    @if (count($associazioni) > 8)
        <div class="d-flex flex-wrap gap-2 mb-2">
            <input type="search" class="form-control form-control-sm w-auto flex-grow-1" placeholder="Cerca un'associazione" aria-label="Cerca un'associazione" data-scelta-cerca>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-scelta-tutte>Seleziona tutte</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-scelta-nessuna>Nessuna</button>
        </div>
    @endif
    <div class="overflow-auto" style="max-height: 16rem">
        @forelse ($associazioni as $associazione)
            <div class="form-check" data-scelta-voce>
                <input class="form-check-input" type="checkbox" name="associazioni[]" value="{{ $associazione->id }}" id="{{ $id }}-{{ $associazione->id }}" @checked(in_array($associazione->id, $scelte, true))>
                <label class="form-check-label text-break" for="{{ $id }}-{{ $associazione->id }}">{{ $associazione->nome }}</label>
            </div>
        @empty
            <p class="text-muted mb-0">Non c'è ancora nessuna associazione.</p>
        @endforelse
    </div>
</div>
@once
    @push('scripts')
        <script src="{{ asset('assets/js/scelta-associazioni.js') }}" defer></script>
    @endpush
@endonce
