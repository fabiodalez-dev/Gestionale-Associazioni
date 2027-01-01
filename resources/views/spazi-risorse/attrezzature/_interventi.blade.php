{{-- Interventi fatti nella scheda: $attrezzatura, $interventi, $metodi --}}
<section class="mt-4" id="interventi" aria-labelledby="titolo-interventi">
    <h2 class="h4" id="titolo-interventi"><i class="bi bi-tools me-2"></i>Interventi</h2>
    @if ($interventi->isEmpty())
        <p class="text-muted">Nessun intervento registrato.</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th>Data</th><th>Intervento</th><th>Costo</th><th>Registrato da</th><th class="text-end">Azioni</th></tr></thead>
                <tbody>
                    @foreach ($interventi as $i)
                        <tr>
                            <td>{{ $i->data->format('d/m/Y') }}</td>
                            <td>{{ $i->descrizione }}@if ($i->nota)<div class="small text-muted" style="white-space: pre-line">{{ $i->nota }}</div>@endif</td>
                            <td>
                                {{ $i->costo === null ? '—' : '€ '.number_format((float) $i->costo, 2, ',', '.') }}
                                @if ($i->movimento !== null)
                                    <span class="badge bg-success">In prima nota</span>
                                @elseif ((float) $i->costo > 0 && auth()->user()?->can('update', $i) && auth()->user()?->can('create', \App\Models\Movimento::class))
                                    <details class="small">
                                        <summary class="py-2">Registra in prima nota</summary>
                                        <form method="POST" action="{{ route('attrezzature.interventi.uscita', $i) }}" class="d-flex flex-wrap gap-2">
                                            @csrf
                                            <select name="metodo" class="form-select w-auto" aria-label="Metodo di pagamento">
                                                @foreach ($metodi as $metodo)<option value="{{ $metodo }}">{{ ucfirst($metodo) }}</option>@endforeach
                                            </select>
                                            <input type="date" name="pagato_il" class="form-control w-auto" aria-label="Pagato il" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ $i->data->toDateString() }}" required>
                                            <button type="submit" class="btn btn-outline-primary">Registra uscita</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                            <td>{{ $i->registrato_da }}</td>
                            <td class="text-end">
                                <a href="{{ route('allegati.index', ['interventi-attrezzatura', $i->id]) }}" class="btn btn-outline-secondary"><i class="bi bi-paperclip me-1"></i>File ({{ $i->media->count() }})</a>
                                @if (auth()->user()?->can('delete', $i) && ($i->movimento === null || auth()->user()?->can('delete', $i->movimento)))
                                    <form method="POST" action="{{ route('attrezzature.interventi.destroy', $i) }}" class="d-inline" data-conferma="Eliminare «{{ $i->descrizione }}» del {{ $i->data->format('d/m/Y') }}? Si eliminano anche i file{{ $i->movimento !== null ? ' e l\'uscita in prima nota' : '' }}.">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i><span class="visually-hidden">Elimina {{ $i->descrizione }}</span></button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @can('create', \App\Models\InterventoAttrezzatura::class)
        <details class="card" @if (old('_modulo') === 'fatto-nuovo') open @endif>
            <summary class="card-header"><i class="bi bi-plus-lg me-1"></i>Intervento fuori programma</summary>
            <form method="POST" action="{{ route('attrezzature.interventi.store', $attrezzatura) }}" enctype="multipart/form-data" class="card-body">
                @csrf
                @include('spazi-risorse.attrezzature._campi-intervento', ['controllo' => null, 'modulo' => 'fatto-nuovo'])
            </form>
        </details>
    @endcan
</section>
