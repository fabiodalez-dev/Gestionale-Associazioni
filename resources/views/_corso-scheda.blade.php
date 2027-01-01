{{-- Scheda del corso e modulo di iscrizione. $azione: url del modulo, $persone: chiave => Socio --}}
@php
    $euro = fn ($n) => '€ '.number_format((float) $n, 2, ',', '.');
    $pieno = $posti === 0 || ($periodi->isNotEmpty() && count($pieni) === $periodi->count());
@endphp
<dl class="row">
    @if ($corso->data_inizio)
        <dt class="col-sm-3">{{ __('Quando') }}</dt>
        <dd class="col-sm-9">{{ $corso->data_inizio->format('d/m/Y') }}{{ $corso->data_fine ? ' – '.$corso->data_fine->format('d/m/Y') : '' }}</dd>
    @endif
    @if ($orari->isNotEmpty())
        <dt class="col-sm-3">{{ __('Orari') }}</dt>
        <dd class="col-sm-9">{{ $orari->implode(', ') }}</dd>
    @endif
    @if ($corso->eta_min !== null || $corso->eta_max !== null)
        <dt class="col-sm-3">{{ __('Età') }}</dt>
        <dd class="col-sm-9">{{ $corso->eta_min ?? 0 }}{{ $corso->eta_max !== null ? '–'.$corso->eta_max : '+' }}</dd>
    @endif
    @if ($posti !== null)
        <dt class="col-sm-3">{{ __('Posti liberi') }}</dt>
        <dd class="col-sm-9">{{ $posti }}</dd>
    @endif
</dl>
@if ($corso->descrizione)<p>{!! nl2br(e($corso->descrizione)) !!}</p>@endif

@if ($errors->any())
    <div class="alert alert-danger" role="alert">@foreach ($errors->all() as $errore)<div>{{ __($errore) }}</div>@endforeach</div>
@endif

@if (! $aperte || $persone === [])
    @if ($piani->isNotEmpty() || $periodi->isNotEmpty())
        <h2 class="h5">{{ __('Costi') }}</h2>
        <ul>
            @foreach ($piani as $piano)<li>{{ $piano->nome }}: {{ $euro($piano->prezzo) }}{{ $piano->aCadenza() ? ' · '.__(\App\Models\PianoAbbonamento::FATTURAZIONI[$piano->fatturazione]) : '' }}@if ($piano->rateScelte() !== []) <span class="text-muted small">({{ $piano->rateSceltePerChiSiIscrive() }})</span>@endif</li>@endforeach
            @foreach ($periodi as $periodo)<li>{{ $periodo->etichetta() }}</li>@endforeach
        </ul>
    @endif
    @if (! $aperte)
        <p class="text-muted">{{ $corso->iscrizioni_online && $corso->iscrizioni_dal?->gt(\App\Support\OraItaliana::oggi()) ? __('Le iscrizioni aprono il ').$corso->iscrizioni_dal->format('d/m/Y').'.' : __('Le iscrizioni online non sono aperte. Per informazioni scrivi all\'associazione.') }}</p>
    @endif
@else
    <form method="POST" action="{{ $azione }}" class="card"><div class="card-body">
        @csrf
        <h2 class="h5">{{ __('Iscrizione') }}</h2>
        @if (count($persone) > 1)
            <div class="mb-3">
                <label class="form-label" for="per">{{ __('Chi si iscrive') }}</label>
                <select class="form-select" id="per" name="per">
                    @foreach ($persone as $chiave => $persona)
                        <option value="{{ $chiave }}" @selected(old('per') === (string) $chiave)>{{ $persona->nome }} {{ $persona->cognome }}</option>
                    @endforeach
                </select>
            </div>
        @else
            <input type="hidden" name="per" value="{{ array_key_first($persone) }}">
            <p>{{ __('Chi si iscrive') }}: <strong>{{ reset($persone)->nome }} {{ reset($persone)->cognome }}</strong></p>
        @endif

        @if ($periodi->isNotEmpty())
            <fieldset class="mb-3">
                <legend class="form-label fs-6">{{ __('Periodi') }}</legend>
                @foreach ($periodi as $periodo)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="periodi_scelti[]" id="per-{{ $periodo->id }}" value="{{ $periodo->id }}" @checked(in_array($periodo->id, (array) old('periodi_scelti'), true))>
                        <label class="form-check-label" for="per-{{ $periodo->id }}">{{ $periodo->etichetta() }}@if (in_array($periodo->id, $pieni, true)) <span class="badge text-bg-secondary">{{ __('Al completo') }}</span>@endif</label>
                    </div>
                @endforeach
            </fieldset>
        @elseif ($piani->isNotEmpty())
            <fieldset class="mb-3">
                <legend class="form-label fs-6">{{ __('Piano') }}</legend>
                @foreach ($piani as $piano)
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="piano_id" id="piano-{{ $piano->id }}" value="{{ $piano->id }}" required @checked(old('piano_id', $piani->count() === 1 ? $piano->id : null) === $piano->id)>
                        <label class="form-check-label" for="piano-{{ $piano->id }}">{{ $piano->nome }}: {{ $euro($piano->prezzo) }}{{ $piano->aCadenza() ? ' · '.__(\App\Models\PianoAbbonamento::FATTURAZIONI[$piano->fatturazione]) : '' }}@if ($piano->rateScelte() !== []) <span class="text-muted small">({{ $piano->rateSceltePerChiSiIscrive() }})</span>@endif</label>
                    </div>
                @endforeach
            </fieldset>
        @else
            <p class="text-muted">{{ __('Il costo lo comunica l\'associazione.') }}</p>
        @endif

        @if ($servizi->isNotEmpty())
            <fieldset class="mb-3">
                <legend class="form-label fs-6">{{ __('Servizi facoltativi') }}</legend>
                @foreach ($servizi as $servizio)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="servizi[]" id="serv-{{ $servizio->id }}" value="{{ $servizio->id }}" @checked(in_array($servizio->id, (array) old('servizi'), true))>
                        <label class="form-check-label" for="serv-{{ $servizio->id }}">{{ $servizio->nome }}: {{ $euro($servizio->prezzo) }}{{ $servizio->per_periodo ? ' '.__('a periodo') : '' }}</label>
                    </div>
                @endforeach
            </fieldset>
        @endif

        @if ($corso->certificato_richiesto !== \App\Models\Corso::CERTIFICATO_NESSUNO && \App\Support\ModalitaAsdAttiva::per($corso->associazione_id))
            <p class="small">{{ __('Per frequentare serve il certificato medico.') }}</p>
        @endif
        @if ($corso->iscrizioni_approvazione)
            <p class="small text-muted">{{ __('L\'associazione valuta la richiesta e ti risponde per email. Paghi solo dopo la conferma.') }}</p>
        @elseif ($corso->iscrizioni_giorni_pagamento)
            <p class="small text-muted">{{ __('Il posto resta tuo se paghi la prima quota entro questi giorni:') }} {{ $corso->iscrizioni_giorni_pagamento }}.</p>
        @endif
        @if ($pieno)<p class="small text-warning-emphasis">{{ __('Il corso è al completo: entri in lista d\'attesa.') }}</p>@endif
        <button type="submit" class="btn btn-primary">{{ $corso->iscrizioni_approvazione ? __('Invia la richiesta') : ($pieno ? __('Entra in lista d\'attesa') : __('Conferma l\'iscrizione')) }}</button>
    </div></form>
@endif
