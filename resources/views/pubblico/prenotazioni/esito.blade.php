<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Esito prenotazione — :nome', ['nome' => $associazione->nome]) }}</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/design-system.css') }}" rel="stylesheet">
    <meta name="theme-color" content="#0D9488">
    <style>
        body { background: #f5f5f7; }
        .brand-header { background: #0D9488; color: #fff; }
        .brand-header img { max-height: 56px; }
        .codice-prenotazione { font-size: 1.75rem; font-weight: 700; letter-spacing: .12em; color: #0D9488; }
        .btn-brand { background: #0D9488; border-color: #0D9488; color: #fff; }
        .btn-brand:hover { background: #e56e0a; border-color: #e56e0a; color: #fff; }
    </style>
</head>
<body>
<div class="container py-4" style="max-width: 560px;">
    <div class="card shadow-sm overflow-hidden">
        <div class="brand-header p-4 text-center">
            @if (filled($associazione->logoUrl()))
                <img src="{{ $associazione->logoUrl('miniatura') }}" alt="{{ $associazione->nome }}" class="mb-2 d-block mx-auto">
            @endif
            <h1 class="h4 mb-0">{{ $associazione->nome }}</h1>
            <div class="small opacity-75">{{ __('Prenotazione evento') }}</div>
        </div>
        <div class="card-body p-4">

            @php
                // In arrivo: la prima parte, oppure il saldo appena versato e non ancora confermato
                $inConferma = ($esitoPagamento ?? null) === 'success'
                    && ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO
                        || ($prenotazione->stato === \App\Models\Prenotazione::STATO_ACCONTO_PAGATO && request('pagamento') === $prenotazione->pagamentoDovuto()?->id));
            @endphp
            {{-- Ritorno dal checkout: banner informativo, fa fede lo stato live --}}
            @if ($inConferma)
                <div class="alert alert-info" role="alert">
                    <i class="bi bi-arrow-repeat me-1"></i>
                    {{ __('Pagamento ricevuto dal gateway: stiamo confermando la prenotazione, questa pagina si aggiorna automaticamente.') }}
                </div>
            @elseif (($esitoPagamento ?? null) === 'cancel' && $prenotazione->stato === \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
                <div class="alert alert-warning" role="alert">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    {{ __('Pagamento annullato. Puoi riprovare finché i posti restano riservati.') }}
                </div>
            @endif

            <div class="mb-3 pb-3 border-bottom">
                <div class="fw-semibold">{{ $evento->titolo }}</div>
                <div class="text-muted small">
                    <i class="bi bi-calendar-event me-1"></i>{{ $evento->data_evento->format('d/m/Y H:i') }}
                    @if (filled($evento->luogo))
                        &middot; <i class="bi bi-geo-alt me-1"></i>{{ $evento->luogo }}
                    @endif
                </div>
                <div class="text-muted small mt-1">
                    {{ __('Posti prenotati:') }} <strong>{{ $prenotazione->posti }}</strong>
                    @if ((float) $prenotazione->importo_totale > 0)
                        &middot; {{ __('Totale:') }} <strong>&euro; {{ number_format((float) $prenotazione->importo_totale, 2, ',', '.') }}</strong>
                    @endif
                    @include('pubblico.prenotazioni._righe')
                </div>
                @include('pubblico.eventi._scheda-uscita')
            </div>

            @if ($prenotazione->stato === \App\Models\Prenotazione::STATO_CONFERMATA)
                <div class="text-center py-3">
                    <i class="bi bi-check-circle-fill text-success" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Prenotazione confermata!') }}</h2>
                    <div class="codice-prenotazione my-2">{{ $prenotazione->codice }}</div>
                    <p class="text-muted mb-0">
                        {{ __('Conserva questo codice: il biglietto con QR ti aspetta nella tua area riservata e ti arriverà anche via email.') }}
                    </p>
                </div>
            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO)
                <div class="text-center py-3">
                    <i class="bi bi-hourglass-split text-warning" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Posti riservati: completa il pagamento') }}</h2>
                    <div class="codice-prenotazione my-2">{{ $prenotazione->codice }}</div>
                    @if ($prenotazione->scadenza_pagamento_at !== null)
                        <p class="text-muted">
                            {{ __('I tuoi posti restano riservati fino alle') }}
                            <strong>{{ $prenotazione->pagareEntro()->format('H:i') }}</strong>
                            {{ __('del :data (', ['data' => $prenotazione->pagareEntro()->format('d/m/Y')]) }}<span id="countdown" data-scadenza="{{ $prenotazione->scadenza_pagamento_at->toIso8601String() }}">&mdash;</span>).
                        </p>
                    @endif
                    @if (Route::has('pubblico.prenotazioni.paga'))
                        <a href="{{ route('pubblico.prenotazioni.paga', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}"
                           class="btn btn-brand mt-2">
                            <i class="bi bi-credit-card me-1"></i>{{ __('Paga ora') }}
                        </a>
                    @else
                        <p class="text-muted small mb-0">{{ __('Riceverai via email il link per completare il pagamento.') }}</p>
                    @endif
                </div>
            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_ACCONTO_PAGATO)
                <div class="text-center py-3">
                    <i class="bi bi-check-circle text-success" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Acconto ricevuto: i tuoi posti sono riservati') }}</h2>
                    <div class="codice-prenotazione my-2">{{ $prenotazione->codice }}</div>
                    <p class="mb-1">{{ __('Saldo da pagare:') }} <strong>&euro; {{ number_format($prenotazione->importoDovuto(), 2, ',', '.') }}</strong></p>
                    @include('pubblico.prenotazioni._acconto')
                    <p class="text-muted small mt-2">{{ __('Il biglietto arriva dopo il saldo.') }}</p>
                    <a href="{{ route('pubblico.prenotazioni.paga', ['associazione' => $associazione->slug, 'prenotazione' => $prenotazione->id]) }}" class="btn btn-brand mt-2">
                        <i class="bi bi-credit-card me-1"></i>{{ __('Paga il saldo') }}
                    </a>
                </div>
            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_APPROVAZIONE)
                <div class="text-center py-3">
                    <i class="bi bi-person-check text-primary" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Richiesta in attesa di approvazione') }}</h2>
                    <div class="codice-prenotazione my-2">{{ $prenotazione->codice }}</div>
                    <p class="text-muted mb-0">
                        {{ __('Questo evento richiede l\'approvazione dell\'associazione: i tuoi posti sono riservati e riceverai un\'email con l\'esito.') }}
                        @if ((float) $prenotazione->importo_totale > 0)
                            {{ __('Se la richiesta verrà approvata ti invieremo il link per completare il pagamento.') }}
                        @endif
                    </p>
                </div>
            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_LISTA_ATTESA)
                <div class="text-center py-3">
                    <i class="bi bi-people-fill text-primary" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Sei in lista d\'attesa') }}</h2>
                    @if ($posizioneCoda !== null)
                        <p class="mb-1">{{ __('Posizione in coda:') }} <strong>{{ $posizioneCoda }}</strong></p>
                    @endif
                    <p class="text-muted mb-0">
                        {{ __('L\'evento è al completo. Se si liberano posti la tua prenotazione verrà promossa automaticamente e riceverai un\'email.') }}
                    </p>
                </div>
            @elseif ($prenotazione->stato === \App\Models\Prenotazione::STATO_SCADUTA)
                <div class="text-center py-3">
                    <i class="bi bi-hourglass-bottom text-warning" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">{{ __('Prenotazione scaduta') }}</h2>
                    <p class="text-muted mb-0">
                        @if (($esitoPagamento ?? null) === 'success')
                            {{ __('Se hai completato il pagamento, è arrivato dopo la scadenza: non pagare di nuovo. Se i posti ci sono ancora la prenotazione si conferma da sola, altrimenti ti scriviamo per restituirti quanto hai pagato. Se invece non hai pagato, puoi fare una nuova prenotazione.') }}
                        @else
                            {{ __('Il pagamento non è arrivato entro la finestra di tempo e i posti sono stati rilasciati. Puoi effettuare una nuova prenotazione.') }}
                        @endif
                    </p>
                </div>
            @else
                <div class="text-center py-3">
                    <i class="bi bi-x-circle text-secondary" style="font-size: 4rem;"></i>
                    @if (filled($prenotazione->motivo_rifiuto))
                        <h2 class="h5 mt-3">{{ __('Richiesta non approvata') }}</h2>
                        <p class="text-muted mb-0">
                            {{ __('L\'associazione non ha approvato la tua richiesta.') }}<br>
                            {{ __('Motivo: :motivo_rifiuto', ['motivo_rifiuto' => $prenotazione->motivo_rifiuto]) }}
                        </p>
                    @else
                        <h2 class="h5 mt-3">{{ __('Prenotazione annullata') }}</h2>
                        @if ($prenotazione->annullata_at !== null)
                            <p class="text-muted mb-0">{{ __('Annullata il :data.', ['data' => \App\Support\OraItaliana::di($prenotazione->annullata_at)?->format('d/m/Y H:i')]) }}</p>
                        @endif
                    @endif
                </div>
            @endif

            <div class="d-flex flex-wrap justify-content-center gap-2 mt-3 pt-3 border-top">
                @include('pubblico._torna-al-sito', ['classe' => 'btn-brand btn-sm'])
                <a href="{{ route('pubblico.home.show', ['associazione' => $associazione->slug]) }}" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i>{{ __('Torna a :nome', ['nome' => $associazione->nome]) }}
                </a>
            </div>
        </div>
    </div>
</div>

@if ($prenotazione->stato === \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO && $prenotazione->scadenza_pagamento_at !== null)
<script @cspNonce>
    (function () {
        var el = document.getElementById('countdown');
        if (!el) return;
        var scadenza = new Date(el.dataset.scadenza).getTime();

        function tick() {
            var diff = Math.max(0, Math.floor((scadenza - Date.now()) / 1000));
            var m = Math.floor(diff / 60);
            var s = diff % 60;
            el.textContent = diff > 0
                ? m + "' " + (s < 10 ? '0' : '') + s + '"'
                : 'tempo scaduto';
            if (diff > 0) setTimeout(tick, 1000);
        }

        tick();
    })();
</script>
@endif
@if ($inConferma)
<script @cspNonce>
    // Il webhook di conferma può arrivare dopo il redirect del gateway:
    // ricarica (senza query string) finché lo stato non si aggiorna
    setTimeout(function () {
        window.location.replace(window.location.pathname);
    }, 5000);
</script>
@endif
</body>
</html>
