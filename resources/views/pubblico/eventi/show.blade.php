@extends('pubblico.layouts.app')

@section('title', $evento->titolo.' — '.$associazione->nome)

@push('dati-strutturati')
    @php $datiStrutturati = app(\App\Services\FrontendPubblico\DatiStrutturati::class); @endphp
    {!! $datiStrutturati->script($datiStrutturati->evento($evento, $associazione, $postiDisponibili)) !!}
@endpush

@php
    // Anteprima social: immagine dell'evento se c'è, altrimenti quella generata (1200x630);
    // se il server non può generarla ($immagineSocial null) resta quella predefinita del layout
    $immagineOg = filled($evento->immagine_url)
        ? (preg_match('~^https?://~i', (string) $evento->immagine_url) ? (string) $evento->immagine_url : url((string) $evento->immagine_url))
        : $immagineSocial;
    $descrizioneOg = filled($evento->descrizione)
        ? \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $evento->descrizione))), 200)
        : $evento->data_evento->locale(app()->getLocale())->translatedFormat(__('j F Y, \\o\\r\\e H:i')).(filled($evento->luogo) ? ' — '.$evento->luogo : '');
@endphp
@section('canonical', route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id]))
@section('og_type', 'event')
@section('og_title', $evento->titolo)
@section('og_description', $descrizioneOg)
@if ($immagineOg !== null)
    @section('og_image', $immagineOg)
    @section('twitter_card', 'summary_large_image')
@endif
@if (! filled($evento->immagine_url) && $immagineOg !== null)
    @push('meta')
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:type" content="image/png">
    @endpush
@endif

@section('content')
    @php
        $esaurito = $postiDisponibili !== null && $postiDisponibili <= 0;
        $tariffe = $evento->tariffe()->attive()->orderByDesc('prezzo')->get();
        $aPagamento = (float) $evento->prezzo > 0 || $tariffe->contains(fn ($t) => (float) $t->prezzo > 0);

        // Motivo specifico per la CTA disabilitata (evento non prenotabile)
        $motivoChiusura = null;
        if (! $evento->isPrenotabile()) {
            if ($evento->isAnnullato()) {
                $motivoChiusura = __('L\'evento è stato annullato.');
            } elseif ($evento->data_evento->lt(\App\Support\OraItaliana::adesso())) {
                $motivoChiusura = __('L\'evento si è già svolto.');
            } elseif (! $evento->iscrizioni_aperte) {
                $motivoChiusura = __('Le iscrizioni a questo evento sono chiuse.');
            } elseif ($evento->iscrizioni_dal !== null && $evento->iscrizioni_dal->gt(\App\Support\OraItaliana::adesso())) {
                $motivoChiusura = __('Le iscrizioni aprono il ').$evento->iscrizioni_dal->format('d/m/Y').' alle '.$evento->iscrizioni_dal->format('H:i').'.';
            } elseif ($evento->iscrizioni_al !== null && $evento->iscrizioni_al->lt(\App\Support\OraItaliana::adesso())) {
                $motivoChiusura = __('Le iscrizioni si sono chiuse il ').$evento->iscrizioni_al->format('d/m/Y').' alle '.$evento->iscrizioni_al->format('H:i').'.';
            } else {
                $motivoChiusura = __('Le prenotazioni per questo evento non sono aperte.');
            }
        }
    @endphp

    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Eventi'), 'url' => route('pubblico.eventi.index', $associazione->slug)],
        ['nome' => $evento->titolo, 'url' => route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id])],
    ]])

    @if ($evento->isAnnullato())
        <div class="alert alert-danger" role="alert"><strong>{{ __('L\'evento è stato annullato.') }}</strong> {{ $evento->avviso_cambio }}</div>
    @elseif ($evento->isRinviato())
        <div class="alert alert-warning" role="alert"><strong>{{ __('L\'evento ha una nuova data.') }}</strong> {{ __('Prima era il :data.', ['data' => $evento->rinviato_dal?->format('d/m/Y H:i')]) }} {{ $evento->avviso_cambio }}</div>
    @endif

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card evento-card shadow-sm">
                @if (filled($evento->immagine_url))
                    <img src="{{ $evento->immagine_url }}" class="evento-card-img" style="height: 280px;" alt="{{ $evento->titolo }}">
                @else
                    <div class="evento-card-placeholder" style="height: 200px;">
                        <i class="bi bi-calendar-event display-4 text-primary"></i>
                    </div>
                @endif
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <h1 class="h3 mb-0">{{ $evento->titolo }}</h1>
                        @if ($evento->solo_soci)
                            <span class="badge text-bg-warning text-nowrap" title="{{ __('Prenotabile solo dai soci attivi') }}">
                                <i class="bi bi-person-badge me-1"></i>{{ __('Riservato ai soci') }}
                            </span>
                        @endif
                        @include('eventi._badge-cambio')
                        @if ($esaurito && ! $evento->isAnnullato())
                            @if ($evento->lista_attesa_attiva)
                                <span class="badge text-bg-warning">{{ __('Lista d\'attesa') }}</span>
                            @else
                                <span class="badge text-bg-danger">{{ __('Esaurito') }}</span>
                            @endif
                        @endif
                    </div>

                    <ul class="list-unstyled text-muted mb-4">
                        <li class="mb-1">
                            <i class="bi bi-calendar3 me-2"></i>{{ $evento->data_evento->format(__('d/m/Y \\o\\r\\e H:i')) }}
                            @if ($evento->data_fine !== null)
                                &rarr; {{ $evento->data_fine->format(__('d/m/Y \\o\\r\\e H:i')) }}
                            @endif
                        </li>
                        @if (filled($evento->luogo))
                            <li class="mb-1"><i class="bi bi-geo-alt me-2"></i>{{ $evento->luogo }}</li>
                        @endif
                        @if ($evento->mappa() !== null)
                            <li class="mb-1"><i class="bi bi-map me-2"></i><a href="{{ $evento->mappa() }}" target="_blank" rel="noopener noreferrer">{{ __('Apri il ritrovo sulla mappa') }}</a></li>
                        @endif
                        <li class="mb-1">
                            <i class="bi bi-tag me-2"></i>
                            @if ($tariffe->isNotEmpty())
                                @foreach ($tariffe->sortBy('extra') as $tariffa)<span class="d-inline-block me-2">{{ $tariffa->nome }}: {{ (float) $tariffa->prezzo > 0 ? '€ '.number_format((float) $tariffa->prezzo, 2, ',', '.') : __('Gratuito') }}</span>@endforeach
                            @elseif ($aPagamento)
                                &euro; {{ __(':prezzo a persona', ['prezzo' => number_format((float) $evento->prezzo, 2, ',', '.')]) }}
                            @else
                                {{ __('Gratuito') }}
                            @endif
                        </li>
                        @if ($aPagamento && $evento->saldoEntro() !== null)
                            <li class="mb-1"><i class="bi bi-wallet2 me-2"></i>{{ __('Acconto del :percentuale% alla prenotazione, saldo entro il :data.', ['percentuale' => $evento->acconto_percentuale, 'data' => $evento->saldoEntro()->format('d/m/Y')]) }} {{ $evento->acconto_rimborsabile ? '' : __('L\'acconto non è rimborsabile se annulli tu.') }}</li>
                        @endif
                        @if ($postiDisponibili !== null && ! $esaurito && ! $evento->isAnnullato())
                            <li class="mb-1">
                                <i class="bi bi-people me-2"></i>{{ $postiDisponibili }} {{ $postiDisponibili === 1 ? __('posto disponibile') : __('posti disponibili') }}
                            </li>
                        @endif
                    </ul>

                    @if (filled($evento->descrizione))
                        <h2 class="h5">{{ __('Descrizione') }}</h2>
                        <p class="mb-0" style="white-space: pre-line;">{{ $evento->descrizione }}</p>
                    @endif
                    @include('pubblico.eventi._scheda-uscita')

                    @php $documenti = $evento->getMedia(\App\Models\Evento::COLLEZIONE_DOCUMENTI); @endphp
                    @if ($documenti->isNotEmpty())
                        <h2 class="h5 mt-4">{{ __('Documenti') }}</h2>
                        <ul class="list-unstyled mb-0">
                            @foreach ($documenti as $documento)
                                <li><a href="{{ route('pubblico.eventi.documenti.apri', ['associazione' => $associazione->slug, 'evento' => $evento->id, 'media' => $documento->id]) }}" target="_blank" rel="noopener" class="text-break"><i class="bi {{ \App\Support\Media\TracciaGpx::e($documento) ? 'bi-signpost-2' : 'bi-file-earmark-pdf' }} me-1"></i>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($documento) }}</a> <span class="text-muted small">({{ $documento->human_readable_size }})</span></li>
                            @endforeach
                        </ul>
                    @endif

                    @if (Route::has('pubblico.eventi.ics'))
                        <a href="{{ route('pubblico.eventi.ics', ['associazione' => $associazione->slug, 'evento' => $evento->id]) }}"
                           class="btn btn-outline-secondary btn-sm mt-3">
                            <i class="bi bi-calendar-plus me-1"></i>{{ __('Aggiungi al calendario (.ics)') }}
                        </a>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card shadow-sm" style="border-radius: var(--ds-radius-lg);">
                <div class="card-body p-4">
                    <h2 class="h5 mb-3">{{ __('Prenota il tuo posto') }}</h2>

                    @if (! $evento->isPrenotabile())
                        <p class="text-muted mb-2">
                            <i class="bi bi-info-circle me-1"></i>
                            {{ $motivoChiusura }}
                        </p>
                        <button type="button" class="btn btn-primary w-100" disabled>
                            <i class="bi bi-ticket-perforated me-1"></i> {{ __('Prenota') }}
                        </button>
                    @elseif (! auth('account')->check())
                        @if ($evento->solo_soci)
                            <p class="text-muted small mb-2">
                                <i class="bi bi-person-badge me-1"></i>
                                {{ __('Evento riservato ai soci: per prenotare serve un account collegato a un socio attivo.') }}
                            </p>
                        @endif
                        <p class="text-muted">{{ __('Per prenotare devi accedere con il tuo account.') }}</p>
                        <a href="{{ route('pubblico.login', $associazione->slug) }}" class="btn btn-primary w-100 mb-2">
                            <i class="bi bi-box-arrow-in-right me-1"></i> {{ __('Accedi per prenotare') }}
                        </a>
                        <a href="{{ route('pubblico.registrazione', $associazione->slug) }}" class="btn btn-outline-secondary w-100">
                            {{ __('Non hai un account? Registrati') }}
                        </a>
                    @elseif ($evento->solo_soci && ! \App\Services\EventiVita\VitaSocialeService::accountAbilitatoSoloSoci(auth('account')->user()))
                        {{-- f.10: CTA spiegata per i non soci --}}
                        <div class="alert alert-warning small">
                            <i class="bi bi-person-badge me-1"></i>
                            <strong>{{ __('Evento riservato ai soci.') }}</strong>
                            {{ __('Può prenotare solo chi ha un account collegato a un socio attivo dell\'associazione. Se sei già socio, chiedi all\'associazione di collegare il tuo account; altrimenti puoi richiedere l\'iscrizione.') }}
                        </div>
                        @if (Route::has('pubblico.account.diventa-socio'))
                            <a href="{{ route('pubblico.account.diventa-socio', $associazione->slug) }}" class="btn btn-primary w-100">
                                <i class="bi bi-person-plus me-1"></i> {{ __('Diventa socio') }}
                            </a>
                        @endif
                    @elseif (Route::has('pubblico.eventi.prenota'))
                        <form method="POST" action="{{ route('pubblico.eventi.prenota', ['associazione' => $associazione->slug, 'evento' => $evento->id]) }}">
                            @csrf
                            @if (! $tariffe->contains('extra', false))
                            <div class="mb-3">
                                <label for="posti" class="form-label">{{ __('Numero di posti') }}</label>
                                <select name="posti" id="posti" class="form-select">
                                    @foreach (range(1, max(1, (int) $evento->max_posti_per_prenotazione)) as $n)
                                        <option value="{{ $n }}" @selected(old('posti') == $n)>{{ $n }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @endif
                            @include('pubblico.eventi._scelta-tariffe', ['massimo' => (int) $evento->max_posti_per_prenotazione, 'socio' => \App\Services\EventiVita\VitaSocialeService::accountAbilitatoSoloSoci(auth('account')->user())])
                            <button type="submit" class="btn btn-primary w-100">
                                @if ($esaurito && $evento->lista_attesa_attiva)
                                    <i class="bi bi-hourglass-split me-1"></i> {{ __('Entra in lista d\'attesa') }}
                                @elseif ($evento->richiede_approvazione)
                                    <i class="bi bi-person-check me-1"></i> {{ __('Richiedi la prenotazione') }}
                                @else
                                    <i class="bi bi-ticket-perforated me-1"></i> {{ __('Prenota') }}
                                @endif
                            </button>
                        </form>
                        @if ($evento->chiedeDati())
                            <p class="text-muted small mt-2 mb-0">{{ __('Dopo aver scelto i posti ti chiederemo gli ultimi dati per la prenotazione.') }}</p>
                        @endif
                        @if ($evento->richiede_approvazione)
                            <p class="text-muted small mt-2 mb-0">
                                {{ __('Le prenotazioni richiedono l\'approvazione dell\'associazione: riceverai un\'email con l\'esito.') }}
                                @if ($aPagamento)
                                    {{ __('Il pagamento sarà richiesto solo dopo l\'approvazione.') }}
                                @endif
                            </p>
                        @elseif ($aPagamento)
                            <p class="text-muted small mt-2 mb-0">
                                {{ __('Il posto resta riservato per 30 minuti in attesa del pagamento.') }}
                            </p>
                        @endif
                    @else
                        <p class="text-muted mb-0">{{ __('Le prenotazioni online saranno disponibili a breve.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Galleria foto pubblica dell'evento (f.24 piano "Organizzazione 3" — modulo relazioni) --}}
    @includeIf('relazioni.pubblico._galleria-evento')
@endsection
