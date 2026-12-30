{{-- Risultati misurabili del progetto --}}
@php
    use App\Models\IndicatoreProgetto;
    // Con un errore si riapre il modulo inviato, con quello che c'era scritto
    $inviato = $errors->any() ? (string) old('_form') : '';
@endphp
<div class="card mb-3" id="risultati"><div class="card-body">
    <h2 class="h5 mb-2"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>Risultati</h2>
    <p class="small text-muted">Quello che si può contare: kg di rifiuti raccolti, km di sentieri puliti, alberi piantati. Ogni valore ha la sua data, così il bilancio sociale prende solo quelli dell'anno.</p>
    @foreach ($progetto->indicatori as $indicatore)
        @php
            $percentuale = $indicatore->percentuale();
            $valore = $inviato === 'valore-'.$indicatore->id;
        @endphp
        <div class="border rounded p-2 mb-2">
            <div class="d-flex justify-content-between gap-2">
                <strong>{{ $indicatore->nome }}</strong>
                @if ($indicatore->pubblico)<span class="badge text-bg-info align-self-start">Pubblico</span>@endif
            </div>
            <div>{{ IndicatoreProgetto::numero($indicatore->raggiunto()) }}@if ($indicatore->valore_previsto !== null) di {{ IndicatoreProgetto::numero($indicatore->valore_previsto) }}@endif {{ $indicatore->unita }}@if ($percentuale !== null) <span class="text-muted small">({{ $percentuale }}%)</span>@endif</div>
            @if ($indicatore->rilevazioni->isNotEmpty() || auth()->user()?->can('update', $progetto))
                <details class="small mt-1" @if ($valore) open @endif><summary>Valori ({{ $indicatore->rilevazioni->count() }})</summary>
                    <ul class="list-unstyled mb-2">
                        @foreach ($indicatore->rilevazioni as $rilevazione)
                            <li class="d-flex justify-content-between align-items-center gap-2 border-bottom py-1">
                                <span>{{ $rilevazione->data->format('d/m/Y') }}: {{ IndicatoreProgetto::numero($rilevazione->valore) }} {{ $indicatore->unita }}@if ($rilevazione->nota) <span class="text-muted">{{ $rilevazione->nota }}</span>@endif</span>
                                @can('update', $progetto)
                                    <form method="POST" action="{{ route('progetti.rilevazioni.destroy', [$progetto, $indicatore, $rilevazione]) }}" data-conferma="Eliminare questo valore?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">Elimina il valore del {{ $rilevazione->data->format('d/m/Y') }}</span></button></form>
                                @endcan
                            </li>
                        @endforeach
                    </ul>
                    @can('update', $progetto)
                        <form method="POST" action="{{ route('progetti.rilevazioni.store', [$progetto, $indicatore]) }}" class="row g-2 align-items-end">
                            @csrf
                            <input type="hidden" name="_form" value="valore-{{ $indicatore->id }}">
                            <div class="col-6"><label class="form-label mb-0" for="data-{{ $indicatore->id }}">Data</label><input type="date" class="form-control form-control-sm" id="data-{{ $indicatore->id }}" name="data" value="{{ $valore ? old('data') : now('Europe/Rome')->toDateString() }}" max="{{ now('Europe/Rome')->toDateString() }}" required></div>
                            <div class="col-6"><label class="form-label mb-0" for="valore-{{ $indicatore->id }}">Quanto ({{ $indicatore->unita }})</label><input type="text" inputmode="decimal" class="form-control form-control-sm" id="valore-{{ $indicatore->id }}" name="valore" value="{{ $valore ? old('valore') : '' }}" maxlength="14" required></div>
                            <div class="col-12"><label class="form-label mb-0" for="nota-{{ $indicatore->id }}">Nota (non va in Trasparenza, compare nel PDF del progetto)</label><input type="text" class="form-control form-control-sm" id="nota-{{ $indicatore->id }}" name="nota" value="{{ $valore ? old('nota') : '' }}" maxlength="255"></div>
                            <div class="col-12"><button type="submit" class="btn btn-sm btn-primary">Aggiungi il valore</button></div>
                        </form>
                    @endcan
                </details>
            @endif
            @can('update', $progetto)
                <details class="small mt-1" @if ($inviato === 'risultato-'.$indicatore->id) open @endif><summary>Modifica</summary>
                    <form method="POST" action="{{ route('progetti.indicatori.update', [$progetto, $indicatore]) }}" class="mt-1">
                        @csrf @method('PUT')
                        @include('progetti._campi-indicatore', ['suffisso' => $indicatore->id])
                        <button type="submit" class="btn btn-sm btn-outline-primary">Salva</button>
                    </form>
                    <form method="POST" action="{{ route('progetti.indicatori.destroy', [$progetto, $indicatore]) }}" class="mt-2" data-conferma="Eliminare questo risultato con tutti i suoi valori?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina il risultato</button></form>
                </details>
            @endcan
        </div>
    @endforeach
    @if ($progetto->indicatori->isEmpty())<p class="text-muted small">Ancora nessun risultato da contare.</p>@endif
    @can('update', $progetto)
        <details @if ($inviato === 'risultato-nuovo') open @endif><summary>Nuovo risultato</summary>
            <form method="POST" action="{{ route('progetti.indicatori.store', $progetto) }}" class="mt-2">
                @csrf
                @include('progetti._campi-indicatore', ['suffisso' => 'nuovo', 'indicatore' => null])
                <button type="submit" class="btn btn-sm btn-primary">Aggiungi</button>
            </form>
        </details>
    @endcan
</div></div>
