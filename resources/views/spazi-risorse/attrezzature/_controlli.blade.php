{{-- Controlli periodici nella scheda: $attrezzatura, $controlli, $metodi --}}
<section class="mt-4" id="controlli" aria-labelledby="titolo-controlli">
    <h2 class="h4" id="titolo-controlli"><i class="bi bi-calendar-check me-2"></i>Controlli</h2>
    @forelse ($controlli as $controllo)
        <div class="card mb-2" data-controllo="{{ $controllo->id }}">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <strong>{{ $controllo->tipo }}</strong>
                        <div>
                            @if ($controllo->prossima_data === null)
                                <span class="badge bg-secondary">Nessuna data</span>
                            @elseif ($controllo->scaduto())
                                <span class="badge bg-danger">Scaduto il {{ $controllo->prossima_data->format('d/m/Y') }}</span>
                            @else
                                Prossima data: <strong>{{ $controllo->prossima_data->format('d/m/Y') }}</strong>
                            @endif
                        </div>
                        <div class="small text-muted">
                            {{ $controllo->ogni_mesi === null ? 'Una volta sola' : ($controllo->ogni_mesi === 1 ? 'Ogni mese' : 'Ogni '.$controllo->ogni_mesi.' mesi') }}
                            @if ($controllo->fornitore) · {{ $controllo->fornitore }}@endif
                            @if ($controllo->costo_previsto !== null) · previsti € {{ number_format((float) $controllo->costo_previsto, 2, ',', '.') }}@endif
                            · {{ $controllo->promemoria_giorni === null ? 'senza email' : 'email '.$controllo->promemoria_giorni.' giorni prima' }}
                        </div>
                    </div>
                    @can('delete', $controllo)
                        <form method="POST" action="{{ route('attrezzature.controlli.destroy', $controllo) }}" data-conferma="Eliminare il controllo «{{ $controllo->tipo }}»? Gli interventi già fatti restano.">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i><span class="visually-hidden">Elimina {{ $controllo->tipo }}</span></button>
                        </form>
                    @endcan
                </div>
                @can('create', \App\Models\InterventoAttrezzatura::class)
                    @php($modulo = 'fatto-'.$controllo->id)
                    <details class="mt-2" @if (old('_modulo') === $modulo) open @endif>
                        <summary class="py-2">Registra intervento</summary>
                        <form method="POST" action="{{ route('attrezzature.interventi.store', $attrezzatura) }}" enctype="multipart/form-data" class="pt-2">
                            @csrf
                            @include('spazi-risorse.attrezzature._campi-intervento')
                        </form>
                    </details>
                @endcan
                @can('update', $controllo)
                    @php($modulo = 'controllo-'.$controllo->id)
                    <details @if (old('_modulo') === $modulo) open @endif>
                        <summary class="py-2">Modifica</summary>
                        <form method="POST" action="{{ route('attrezzature.controlli.update', $controllo) }}" class="pt-2">
                            @csrf @method('PUT')
                            @include('spazi-risorse.attrezzature._campi-controllo')
                        </form>
                    </details>
                @endcan
            </div>
        </div>
    @empty
        <p class="text-muted">Nessun controllo. Aggiungi quelli che vuoi ricordare, per esempio revisione, assicurazione o batteria.</p>
    @endforelse
    @can('create', \App\Models\ControlloAttrezzatura::class)
        <details class="card" @if (old('_modulo') === 'controllo-nuovo') open @endif>
            <summary class="card-header"><i class="bi bi-plus-lg me-1"></i>Nuovo controllo</summary>
            <form method="POST" action="{{ route('attrezzature.controlli.store', $attrezzatura) }}" class="card-body">
                @csrf
                @include('spazi-risorse.attrezzature._campi-controllo', ['controllo' => null, 'modulo' => 'controllo-nuovo'])
            </form>
        </details>
    @endcan
</section>
