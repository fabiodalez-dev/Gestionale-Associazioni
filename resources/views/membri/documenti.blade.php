@extends('membri.pagina')

@section('title', __('Documenti'))

@section('pagina')
@include('membri._testi')

@if ($documenti->isEmpty() && $verbali->isEmpty() && $testi->isEmpty())
    <p class="text-muted">{{ __('L\'associazione non ha ancora messo documenti a disposizione dei soci.') }}</p>
@endif

@foreach ($documenti as $categoria => $gruppo)
    <h2 class="h5 mt-4">{{ $categoria }}</h2>
    <div class="list-group">
        @foreach ($gruppo as $documento)
            <a href="{{ $pagina->rotta('documenti.download', $documento->id) }}" class="list-group-item list-group-item-action py-3">
                <i class="bi bi-download me-2"></i><span class="fw-semibold text-break">{{ $documento->nome_file }}</span>
                @if ($documento->descrizione) <span class="d-block text-muted">{{ $documento->descrizione }}</span> @endif
            </a>
        @endforeach
    </div>
@endforeach

@if ($verbali->isNotEmpty())
    <h2 class="h5 mt-4">{{ __('Verbali delle assemblee') }}</h2>
    <div class="list-group">
        @foreach ($verbali as $verbale)
            <a href="{{ $pagina->rotta('verbali.pdf', $verbale->id) }}" class="list-group-item list-group-item-action py-3">
                <i class="bi bi-file-pdf me-2"></i><span class="fw-semibold">{{ $verbale->titolo }}</span>
                <span class="d-block text-muted">{{ __($verbale->tipo_riunione) }} · {{ $verbale->data_riunione->format('d/m/Y') }}</span>
            </a>
        @endforeach
    </div>
@endif

@if ($impostazioni->attiva || $richieste->isNotEmpty())
    <h2 class="h5 mt-4" id="libri">{{ __('Consultare i libri sociali') }}</h2>
@endif

@if ($impostazioni->attiva)
    <div class="card mb-4"><div class="card-body">
        <p>{{ __('Puoi chiedere di vedere i libri dell\'associazione. La segreteria ti risponde con un appuntamento.') }}
            @if ($impostazioni->copia_ammessa) {{ __('Per i verbali può darti una copia a tempo, con il tuo nome su ogni pagina.') }} @endif
            {{ __('Il libro dei soci contiene i dati di altre persone: si guarda solo in sede.') }}
            @if ($impostazioni->giorni_risposta) {{ __('La risposta arriva entro :giorni giorni.', ['giorni' => $impostazioni->giorni_risposta]) }} @endif
        </p>
        @if ($impostazioni->istruzioni) <p class="text-break">{!! nl2br(e($impostazioni->istruzioni)) !!}</p> @endif
        <form method="POST" action="{{ $pagina->rotta('consultazioni.store') }}">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="libro">{{ __('Cosa vuoi vedere') }}</label>
                <select class="form-select" id="libro" name="libro" required>
                    @foreach ($libri as $codice => $nome)<option value="{{ $codice }}" @selected(old('libro') === $codice)>{{ __($nome) }}</option>@endforeach
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label" for="dettagli">{{ __('Periodo o argomento che ti interessa') }}</label>
                <textarea class="form-control" id="dettagli" name="dettagli" rows="3" maxlength="2000">{{ old('dettagli') }}</textarea>
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Invia richiesta') }}</button>
        </form>
    </div></div>
@endif

@if ($richieste->isNotEmpty())
    <div class="card mb-4">
        <div class="card-header">{{ __('Richieste inviate') }}</div>
        <ul class="list-group list-group-flush">
            @foreach ($richieste as ['richiesta' => $r, 'mia' => $mia, 'copia' => $copia])
                <li class="list-group-item">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <span class="fw-semibold">{{ __($libri[$r->libro] ?? $r->libro) }}</span>
                        <span class="badge text-bg-{{ $r->esito === null ? 'warning' : 'secondary' }}">{{ $r->esito === null ? __('In attesa di risposta') : __($esiti[$r->esito] ?? $r->esito) }}</span>
                    </div>
                    <div class="text-muted">{{ __('Inviata il :data', ['data' => $r->created_at?->timezone('Europe/Rome')->format('d/m/Y')]) }}@if ($r->esito === null && $r->entro_il) · {{ __('risposta entro il :data', ['data' => $r->entro_il->format('d/m/Y')]) }}@endif</div>
                    @if (! $mia)
                        <div class="text-muted">{{ __('Inviata da un\'altra persona: la risposta la vede solo chi ha chiesto.') }}</div>
                    @else
                    @if ($r->dettagli) <div class="text-muted text-break">{!! nl2br(e($r->dettagli)) !!}</div> @endif
                    @if ($r->appuntamento_il) <div>{{ __('Ti aspettiamo il :data alle :ora.', ['data' => $r->appuntamento_il->format('d/m/Y'), 'ora' => $r->appuntamento_il->format('H:i')]) }}</div> @endif
                    @if ($r->risposta) <div class="text-break">{!! nl2br(e($r->risposta)) !!}</div> @endif
                    @if ($copia)
                        <a href="{{ $copia }}" class="btn btn-outline-primary mt-2">{{ __('Apri la copia') }}</a>
                        <div class="text-muted mt-1">{{ __('Disponibile fino al :data. È per uso personale.', ['data' => $r->copia_scade_il?->timezone('Europe/Rome')->format('d/m/Y H:i')]) }}</div>
                    @elseif ($r->copia_scade_il)
                        <div class="text-muted">{{ __('La copia non è più disponibile.') }}</div>
                    @endif
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
@endsection
