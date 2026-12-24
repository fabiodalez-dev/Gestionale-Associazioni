{{-- Pagina di una gara, nel gestionale e in area soci. $rotte: prefisso dei nomi delle rotte --}}
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <p>
        <strong>{{ $convocazione->inizio->format('d/m/Y H:i') }}</strong>{{ $convocazione->luogo ? ', '.$convocazione->luogo : '' }}
        @if ($convocazione->ritrovo)<br>Ritrovo: {{ $convocazione->ritrovo->format('d/m/Y H:i') }}@endif
        <br>Rispondere entro il {{ $convocazione->rispondi_entro->format('d/m/Y') }}
    </p>
    @if ($convocazione->note)<p>{!! nl2br(e($convocazione->note)) !!}</p>@endif
    @if ($convocazione->annullata)<div class="alert alert-secondary">La convocazione è annullata.</div>@endif

    <h2 class="h5">Convocati <span class="text-muted fw-normal">({{ $convocati->where('stato', 'presente')->count() }} su {{ $convocati->count() }})</span></h2>
    <ul class="list-group mb-3">
        @foreach ($convocati as $convocato)
            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>
                    {{ $convocato->socio->cognome }} {{ $convocato->socio->nome }}
                    <span class="badge {{ ['presente' => 'text-bg-success', 'assente' => 'text-bg-secondary'][$convocato->stato] ?? 'text-bg-light border' }}">{{ \App\Models\Convocato::STATI[$convocato->stato] ?? $convocato->stato }}</span>
                    @foreach ($avvisi[$convocato->socio_id] ?? [] as $avviso)<span class="badge text-bg-warning">{{ $avviso }}</span> @endforeach
                    @if ($convocato->risposto_da)<span class="d-block small text-muted">{{ $convocato->motivo ? $convocato->motivo.' · ' : '' }}{{ $convocato->risposto_da }}, {{ $convocato->risposto_il?->timezone('Europe/Rome')->format('d/m H:i') }}</span>@endif
                </span>
                @if ($modifica && ! $chiusa)
                    <form method="POST" action="{{ route($rotte.'risposta', [$convocazione, $convocato->id]) }}" class="d-flex gap-2">
                        @csrf
                        <button type="submit" name="stato" value="presente" class="btn btn-outline-success btn-sm" aria-label="{{ $convocato->socio->nome_completo }} ci sarà">Ci sarà</button>
                        <button type="submit" name="stato" value="assente" class="btn btn-outline-secondary btn-sm" aria-label="{{ $convocato->socio->nome_completo }} non ci sarà">Non ci sarà</button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
    <p><a class="btn btn-outline-primary" href="{{ route($rotte.'distinta', $convocazione) }}"><i class="bi bi-file-pdf me-1"></i>Distinta (PDF)</a></p>

    @if ($modifica && $iniziata && ! $convocazione->annullata)
        <form method="POST" action="{{ route($rotte.'risultato', $convocazione) }}" class="row g-2 align-items-end mb-3">
            @csrf
            <div class="col-md-6"><label class="form-label" for="risultato">Risultato</label><input type="text" class="form-control" id="risultato" name="risultato" maxlength="150" value="{{ old('risultato', $convocazione->risultato) }}"></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary">Salva</button></div>
        </form>
    @elseif ($convocazione->risultato)
        <p>Risultato: {{ $convocazione->risultato }}</p>
    @endif

    @if ($modifica && ! $chiusa)
        <h2 class="h5 mt-4">Modifica</h2>
        @include('asd.squadre._modulo', ['azione' => route($rotte.'update', $convocazione), 'gia' => $convocati->pluck('socio_id')->all()])
        <form method="POST" action="{{ route($rotte.'annulla', $convocazione) }}" data-conferma="Annullare la convocazione? I convocati ricevono un avviso.">@csrf<button type="submit" class="btn btn-outline-danger btn-sm">Annulla la convocazione</button></form>
    @endif
