{{-- Com'è andato il turno: testo e pochi file --}}
@php $fileRelazione = $turno->relazione(); $massimo = \App\Services\VolontariTurni\RelazioneTurno::MASSIMO_FILE; @endphp
<div class="card mb-3" id="relazione">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-journal-text me-1"></i>Com'è andata</div>
    <div class="card-body">
        @foreach ($turno->contributi->load('socio') as $contributo)
            <div class="border rounded p-2 mb-2">
                <div class="d-flex justify-content-between align-items-center gap-2">
                    <span class="small text-muted">{{ $contributo->socio?->nome_completo ?? 'Un volontario' }}, {{ $contributo->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</span>
                    @can('update', $turno)
                        <form method="POST" action="{{ route('turni.contributi.elimina', [$turno, $contributo]) }}" data-conferma="Eliminare questo racconto?">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">Elimina il racconto</span></button>
                        </form>
                    @endcan
                </div>
                <p class="mb-0" style="white-space: pre-line;">{{ $contributo->testo }}</p>
            </div>
        @endforeach
        @if ($fileRelazione->isNotEmpty())
            <ul class="list-group mb-3">
                @foreach ($fileRelazione as $file)
                    @php $nomeFile = \App\Http\Controllers\AllegatiController::nomeAllegato($file); @endphp
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <a class="text-break" href="{{ route('turni.relazione.scarica', [$turno, $file->id]) }}">{{ $nomeFile }}</a>
                        @can('update', $turno)
                            <form method="POST" action="{{ route('turni.relazione.elimina', [$turno, $file->id]) }}" data-conferma="Eliminare questo file?">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">Elimina {{ $nomeFile }}</span></button>
                            </form>
                        @endcan
                    </li>
                @endforeach
            </ul>
        @endif
        @can('update', $turno)
            <form method="POST" action="{{ route('turni.relazione', $turno) }}" enctype="multipart/form-data">
                @csrf @method('PUT')
                <div class="mb-3">
                    <label class="form-label" for="nota">Relazione</label>
                    <textarea class="form-control @error('nota') is-invalid @enderror" id="nota" name="nota" rows="4" maxlength="5000">{{ old('nota', $turno->esito_sopralluogo) }}</textarea>
                    @error('nota')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @if ($fileRelazione->count() < $massimo)
                    @include('volontari-turni.turni._file-relazione', ['idCampo' => 'fileRelazione', 'restano' => $massimo - $fileRelazione->count()])
                @endif
                <button type="submit" class="btn btn-primary">Salva la relazione</button>
            </form>
            <p class="form-text mb-0">Per {{ \App\Services\VolontariTurni\RelazioneTurno::GIORNI }} giorni dopo il turno anche i volontari confermati possono aggiungere la loro parte, dall'area soci.</p>
        @else
            <p class="mb-0" style="white-space: pre-line;">{{ $turno->esito_sopralluogo ?? ($turno->haRelazione() ? '' : 'Nessuna relazione.') }}</p>
        @endcan
    </div>
</div>
