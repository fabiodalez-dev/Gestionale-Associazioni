{{-- Chiusura dell'esercizio: $esercizio (in vigore), $riaperture, $assemblee, $rendiconto --}}
<div class="card mb-4" id="esercizio">
    <div class="card-header"><i class="bi {{ $esercizio ? 'bi-lock' : 'bi-unlock' }} me-2"></i>Esercizio {{ $rendiconto->anno }}: {{ $esercizio ? 'chiuso' : 'aperto' }}</div>
    <div class="card-body">
        @if ($esercizio)
            <p class="mb-2">Chiuso il {{ $esercizio->chiuso_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($esercizio->chiusoDa) da {{ $esercizio->chiusoDa->nome }} {{ $esercizio->chiusoDa->cognome }}@endif.
                @if ($esercizio->riunione) Approvato in: <a href="{{ route('riunioni.show', $esercizio->riunione) }}">{{ $esercizio->riunione->titolo }}</a>.@endif
                I movimenti dell'anno non si cambiano più e il rendiconto resta quello approvato.</p>
            @can('riapri', $esercizio)
                <form method="POST" action="{{ route('esercizi.riapri', $esercizio) }}" class="row g-2 align-items-end" data-conferma="Riaprire l'esercizio? Il rendiconto approvato potrà cambiare.">
                    @csrf
                    <div class="col-md-8">
                        <label class="form-label" for="motivo_riapertura">Motivo della riapertura</label>
                        <input type="text" class="form-control" id="motivo_riapertura" name="motivo" minlength="5" maxlength="1000" required value="{{ old('motivo') }}">
                    </div>
                    <div class="col-md-4"><button type="submit" class="btn btn-outline-danger">Riapri l'esercizio</button></div>
                </form>
            @endcan
        @elseif ($rendiconto->anno >= now('Europe/Rome')->year)
            <p class="text-muted mb-0">Si chiude quando l'anno è finito.</p>
        @else
            @can('create', \App\Models\Esercizio::class)
                <p>Dopo l'approvazione del rendiconto chiudi l'esercizio: i suoi movimenti non si potranno più aggiungere, modificare o eliminare. Un pagamento online che arriva dopo si registra alla data di quel giorno.</p>
                @if ($rendiconto->daClassificare()['numero'] > 0)
                    <p class="text-danger">Ci sono movimenti fuori dal rendiconto: se usi i Modelli D o E, assegna prima le voci.</p>
                @endif
                <form method="POST" action="{{ route('esercizi.chiudi') }}" class="row g-2 align-items-end" data-conferma="Chiudere l'esercizio {{ $rendiconto->anno }}?">
                    @csrf
                    <input type="hidden" name="anno" value="{{ $rendiconto->anno }}">
                    <div class="col-md-8">
                        <label class="form-label" for="riunione_id">Assemblea che ha approvato il rendiconto (facoltativa)</label>
                        <select class="form-select" id="riunione_id" name="riunione_id">
                            <option value="">—</option>
                            @foreach ($assemblee as $assemblea)
                                <option value="{{ $assemblea->id }}" @selected(old('riunione_id') === $assemblea->id)>{{ $assemblea->titolo }} ({{ $assemblea->data_ora?->format('d/m/Y') }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4"><button type="submit" class="btn btn-primary">Chiudi l'esercizio</button></div>
                </form>
            @endcan
        @endif
        @foreach ($riaperture as $riapertura)
            <p class="small text-muted mt-2 mb-0">Riaperto il {{ $riapertura->riaperto_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($riapertura->riapertoDa) da {{ $riapertura->riapertoDa->nome }} {{ $riapertura->riapertoDa->cognome }}@endif: {{ $riapertura->motivo_riapertura }}</p>
        @endforeach
    </div>
</div>
