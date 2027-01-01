{{-- Chiusura dell'esercizio: $esercizio (in vigore), $riaperture, $assemblee, $rendiconto, $associazione, $fiscali --}}
@php $calendario = $rendiconto->calendario; @endphp
<div class="card mb-4" id="esercizio">
    <div class="card-header"><i class="bi {{ $esercizio ? 'bi-lock' : 'bi-unlock' }} me-2"></i>Esercizio {{ $calendario->etichetta($rendiconto->anno) }}: {{ $esercizio ? 'chiuso' : 'aperto' }}</div>
    <div class="card-body">
        @if ($esercizio)
            <p class="mb-2">Chiuso il {{ $esercizio->chiuso_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($esercizio->chiusoDa) da {{ $esercizio->chiusoDa->nome }} {{ $esercizio->chiusoDa->cognome }}@endif.
                @if ($esercizio->riunione) Approvato in: <a href="{{ route('riunioni.show', $esercizio->riunione) }}">{{ $esercizio->riunione->titolo }}</a>.@endif
                I suoi movimenti non si cambiano più e il rendiconto resta quello approvato.</p>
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
        @elseif (! $calendario->finito($rendiconto->anno))
            <p class="text-muted mb-0">Finisce il {{ $calendario->al($rendiconto->anno)->format('d/m/Y') }}: dopo si potrà chiudere.</p>
        @else
            @can('create', \App\Models\Esercizio::class)
                <p>Dopo l'approvazione del rendiconto chiudi l'esercizio: i suoi movimenti non si potranno più aggiungere, modificare o eliminare. Un pagamento online che arriva dopo si registra alla data di quel giorno.</p>
                @if ($rendiconto->daClassificare()['numero'] > 0)
                    <p class="text-danger">Ci sono movimenti fuori dal rendiconto: se usi i Modelli D o E, assegna prima le voci.</p>
                @endif
                @if ($fiscali !== [])
                    <div class="alert alert-warning" data-controlli-fiscali>
                        <p class="mb-1">Prima di chiudere, porta questi segnali al consulente:</p>
                        <ul class="mb-1">@foreach ($fiscali as $voce)<li>{{ $voce['nome'] }}: {{ $voce['dato'] }}{{ $voce['stato'] === 'dati_mancanti' ? ' (ci sono entrate senza una natura scelta)' : '' }}</li>@endforeach</ul>
                        <a href="{{ route('soglie.index', ['anno' => $rendiconto->anno]) }}" class="alert-link">Vedi le soglie</a>
                    </div>
                @endif
                <form method="POST" action="{{ route('esercizi.chiudi') }}" class="row g-2 align-items-end" data-conferma="Chiudere l'esercizio {{ $calendario->etichetta($rendiconto->anno) }}?">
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
        @can('manageSettings', $associazione)
            @php
                // Mese e primo esercizio già scelti restano quelli: salvare di nuovo non sposta nulla
                ['anno' => $primo, 'mese' => $mese] = collect($calendario->cambi())->last() ?? ['anno' => 0, 'mese' => 1];
                $anniPeriodo = collect(range(\App\Support\OraItaliana::oggi()->year - 3, \App\Support\OraItaliana::oggi()->year + 2))->push($primo)->filter()->unique()->sort();
            @endphp
            <details class="mt-3" @if ($errors->hasAny(['mese_inizio', 'dal_esercizio'])) open @endif>
                <summary>Quando comincia l'esercizio: {{ \Illuminate\Support\Carbon::create(2026, $mese, 1)->translatedFormat('F') }}</summary>
                <form method="POST" action="{{ route('esercizi.periodo') }}" class="row g-2 align-items-end mt-1">
                    @csrf
                    <div class="col-6 col-md-4">
                        <label class="form-label" for="mese_inizio">Mese di inizio</label>
                        <select class="form-select" id="mese_inizio" name="mese_inizio">
                            @foreach (range(1, 12) as $m)<option value="{{ $m }}" @selected((int) old('mese_inizio', $mese) === $m)>{{ ucfirst(\Illuminate\Support\Carbon::create(2026, $m, 1)->translatedFormat('F')) }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label" for="dal_esercizio">Dall'esercizio che finisce nel</label>
                        <select class="form-select" id="dal_esercizio" name="dal_esercizio">
                            <option value="0">Da sempre</option>
                            @foreach ($anniPeriodo as $a)<option value="{{ $a }}" @selected((int) old('dal_esercizio', $primo) === $a)>{{ $a }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-4"><button type="submit" class="btn btn-outline-primary">Salva periodo</button></div>
                    <div class="col-12 form-text">Vale per report, rendiconto, preventivo, statistiche, soglie e chiusura. Compensi sportivi, donazioni, cinque per mille e IVA restano per anno solare. Se cambi mese in corsa, il primo esercizio nuovo comincia quando finisce il vecchio: può durare meno o più di dodici mesi, quindi senti prima il tuo consulente.</div>
                </form>
            </details>
        @endcan
    </div>
</div>
