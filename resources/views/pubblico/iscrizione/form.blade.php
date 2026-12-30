@extends('pubblico.layouts.app')

@section('title', __('Iscriviti — ').$associazione->nome)

@section('content')
    <div class="row justify-content-center">
        <div class="col-12 col-md-10 col-lg-7">
            <div class="card shadow-sm" style="border-radius: var(--ds-radius-lg);">
                <div class="card-body p-4">
                    <h1 class="h4 mb-1">{{ __('Iscriviti a :nome', ['nome' => $associazione->nome]) }}</h1>
                    @if ($account !== null)
                        <p class="text-muted small mb-3">
                            {{ __('Ciao :nome! Compila il modulo per richiedere l\'iscrizione come socio. Nome, cognome ed email arrivano dal tuo account.', ['nome' => $account->nome]) }}
                        </p>
                    @else
                        <p class="text-muted small mb-3">
                            {{ __('Compila il modulo per richiedere l\'iscrizione come socio: non serve un account. Hai già un account?') }} <a href="{{ route('pubblico.login', $associazione->slug) }}">{{ __('Accedi') }}</a>
                            {{ __('e i tuoi dati verranno compilati automaticamente.') }}
                        </p>
                    @endif

                    @if ($ultimaRifiutata?->isUnita())
                        <div class="alert alert-info" role="alert">
                            <i class="bi bi-info-circle me-1"></i>{{ __('L\'associazione ha già la tua scheda: chiedile di collegarla a questo account, senza inviare una nuova richiesta.') }}
                        </div>
                    @elseif ($ultimaRifiutata !== null)
                        <div class="alert alert-warning" role="alert">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            {{ __('La tua richiesta precedente è stata rifiutata') }}
                            @if ($ultimaRifiutata->motivo_rifiuto)
                                {{ __('con questo motivo:') }} <strong>{{ $ultimaRifiutata->motivo_rifiuto }}</strong>.
                            @else
                                .
                            @endif
                            {{ __('Puoi inviarne una nuova.') }}
                        </div>
                    @endif

                    @if ($schema['intro_html'] !== null)
                        {{-- Già sanitizzata con mews/purifier da FormIscrizioneService --}}
                        <div class="mb-3">{!! $schema['intro_html'] !!}</div>
                    @endif

                    @php
                        // Il pulsante «Calcola» (#211) ha senso solo se il modulo chiede tutti i dati che servono
                        $campiVisibili = array_column(array_filter($schema['campi_standard'], fn (array $riga) => $riga['visibile']), 'campo');
                        $calcoloCf = array_diff(['data_nascita', 'sesso', 'luogo_nascita'], $campiVisibili) === [];
                    @endphp
                    <form method="POST" target="_self" action="{{ route('pubblico.iscriviti.store', ['associazione' => $associazione->slug] + \App\Support\PaginaIncorporata::restaDentro(request(), $associazione)) }}" data-calcolo-cf="{{ route('pubblico.iscriviti.codice-fiscale', $associazione->slug) }}" novalidate @if ($conAllegati) enctype="multipart/form-data" @endif>
                        @csrf
                        <x-honeypot />
                        {{-- Referral "porta un amico" (f.23 piano "Organizzazione 3" — modulo relazioni) --}}
                        @includeIf('relazioni._referral-hidden')
                        @if ($ritorno !== null)<input type="hidden" name="ritorno" value="{{ $ritorno }}">@endif

                        <div class="row g-3">
                            {{-- Ospite senza account: anagrafica dal form --}}
                            @if ($account === null)
                                <div class="col-md-6">
                                    <label for="campo-nome" class="form-label">{{ __('Nome') }} <span class="text-danger">*</span></label>
                                    <input type="text" name="nome" id="campo-nome" value="{{ old('nome') }}"
                                           class="form-control @error('nome') is-invalid @enderror" required>
                                    @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-md-6">
                                    <label for="campo-cognome" class="form-label">{{ __('Cognome') }} <span class="text-danger">*</span></label>
                                    <input type="text" name="cognome" id="campo-cognome" value="{{ old('cognome') }}"
                                           class="form-control @error('cognome') is-invalid @enderror" required>
                                    @error('cognome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                                <div class="col-12">
                                    <label for="campo-email" class="form-label">{{ __('Email') }} <span class="text-danger">*</span></label>
                                    <input type="email" name="email" id="campo-email" value="{{ old('email') }}"
                                           class="form-control @error('email') is-invalid @enderror" required autocomplete="email">
                                    @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            @endif

                            {{-- Campi anagrafici standard (schema-driven, solo i visibili) --}}
                            @foreach ($schema['campi_standard'] as $riga)
                                @continue(! $riga['visibile'])
                                @php
                                    $campo = $riga['campo'];
                                    $label = \App\Services\Iscrizioni\FormIscrizioneService::LABELS[$campo] ?? $campo;
                                    $label = __($label);
                                    $tipo = match ($campo) {
                                        'telefono' => 'tel',
                                        'data_nascita' => 'date',
                                        default => 'text',
                                    };
                                @endphp
                                <div class="col-md-6">
                                    <label for="campo-{{ $campo }}" class="form-label">
                                        {{ $label }}
                                        @if ($riga['obbligatorio'])<span class="text-danger">*</span>@endif
                                    </label>
                                    @if ($campo === 'sesso')
                                    <select name="sesso" id="campo-sesso" class="form-select @error('sesso') is-invalid @enderror" @required($riga['obbligatorio'])>
                                        <option value="">—</option>
                                        <option value="F" @selected(old('sesso') === 'F')>{{ __('Femmina') }}</option>
                                        <option value="M" @selected(old('sesso') === 'M')>{{ __('Maschio') }}</option>
                                    </select>
                                    @else
                                    <input type="{{ $tipo }}" name="{{ $campo }}" id="campo-{{ $campo }}"
                                           value="{{ old($campo) }}"
                                           class="form-control @error($campo) is-invalid @enderror"
                                           @required($riga['obbligatorio'])
                                           @if ($campo === 'cap') inputmode="numeric" maxlength="5" @endif
                                           @if (in_array($campo, ['cap', 'citta', 'provincia'], true)) data-indirizzo="{{ $campo }}" data-indirizzi-url="{{ url('a/'.$associazione->slug.'/indirizzi') }}" @endif
                                           @if ($campo === 'provincia') maxlength="2" @endif
                                           @if ($campo === 'codice_fiscale') maxlength="16" style="text-transform: uppercase;" aria-describedby="messaggio-codice_fiscale" @endif
                                           @if ($campo === 'provincia_nascita') maxlength="2" style="text-transform: uppercase;" @endif>
                                    @endif
                                    @if ($campo === 'codice_fiscale')
                                        @if ($calcoloCf)
                                        <button type="button" class="btn btn-outline-secondary mt-2" style="min-height: 40px;" hidden data-calcolo-cf-pulsante aria-describedby="messaggio-codice_fiscale"
                                                data-errore="{{ __('Calcolo non riuscito: riprova tra poco o scrivi il codice a mano.') }}">
                                            <i class="bi bi-calculator me-1" aria-hidden="true"></i>{{ __('Calcola dai dati') }}
                                        </button>
                                        @endif
                                        <div class="form-text" id="messaggio-codice_fiscale" data-calcolo-cf-messaggio aria-live="polite"></div>
                                    @endif
                                    @error($campo)
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            @endforeach

                            {{-- Tutore per iscritti minorenni (f.22 piano "Gestione 2" — modulo membri):
                                 mostrato/obbligatorio quando la data di nascita indica età < 18 --}}
                            @if (app(\App\Services\Iscrizioni\FormIscrizioneService::class)->raccoglieDataNascita($schema))
                                @php
                                    $tutoreVisibile = old('tutore_nome') || old('tutore_codice_fiscale') || $errors->has('tutore_nome') || $errors->has('tutore_telefono') || $errors->has('tutore_email') || $errors->has('tutore_codice_fiscale');
                                @endphp
                                <div class="col-12 {{ $tutoreVisibile ? '' : 'd-none' }}" id="blocco-tutore">
                                    <div class="border rounded p-3 bg-body-tertiary">
                                        <div class="fw-semibold mb-2">
                                            <i class="bi bi-person-exclamation me-1"></i>{{ __('Dati del tutore') }}
                                            <span class="badge bg-info text-dark">{{ __('Iscritto minorenne') }}</span>
                                        </div>
                                        <p class="text-muted small mb-3">{{ __('Chi si iscrive è minorenne: indica i dati di un genitore o tutore.') }}</p>
                                        <div class="row g-3">
                                            <div class="col-md-4">
                                                <label for="campo-tutore_nome" class="form-label">{{ __('Nome del tutore') }} <span class="text-danger">*</span></label>
                                                <input type="text" name="tutore_nome" id="campo-tutore_nome" maxlength="150"
                                                       value="{{ old('tutore_nome') }}"
                                                       class="form-control @error('tutore_nome') is-invalid @enderror">
                                                @error('tutore_nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                            </div>
                                            <div class="col-md-4">
                                                <label for="campo-tutore_telefono" class="form-label">{{ __('Telefono del tutore') }} <span class="text-danger">*</span></label>
                                                <input type="tel" name="tutore_telefono" id="campo-tutore_telefono" maxlength="30"
                                                       value="{{ old('tutore_telefono') }}"
                                                       class="form-control @error('tutore_telefono') is-invalid @enderror">
                                                @error('tutore_telefono')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                            </div>
                                            <div class="col-md-4">
                                                <label for="campo-tutore_email" class="form-label">{{ __('Email del tutore') }} <span class="text-danger">*</span></label>
                                                <input type="email" name="tutore_email" id="campo-tutore_email" maxlength="255"
                                                       value="{{ old('tutore_email') }}"
                                                       class="form-control @error('tutore_email') is-invalid @enderror">
                                                @error('tutore_email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                            </div>
                                            @if (($cfTutore ?? 'no') !== \App\Settings\AsdSettings::MODULO_NO)
                                                {{-- Modalità ASD/SSD (fase 8): per le ricevute intestate a chi paga --}}
                                                <div class="col-md-4">
                                                    <label for="campo-tutore_codice_fiscale" class="form-label">{{ __('Codice fiscale del tutore') }} @if ($cfTutore === \App\Settings\AsdSettings::MODULO_OBBLIGATORIA)<span class="text-danger">*</span>@endif</label>
                                                    <input type="text" name="tutore_codice_fiscale" id="campo-tutore_codice_fiscale" maxlength="16" autocomplete="off"
                                                           value="{{ old('tutore_codice_fiscale') }}" style="text-transform: uppercase;" aria-describedby="aiuto-tutore_codice_fiscale"
                                                           class="form-control @error('tutore_codice_fiscale') is-invalid @enderror">
                                                    @error('tutore_codice_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                    <div class="form-text" id="aiuto-tutore_codice_fiscale">{{ __('Va sulle ricevute per la detrazione delle spese sportive.') }}</div>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endif

                            {{-- Campi personalizzati del tenant (tipi reali da config_campi) --}}
                            @foreach ($schema['campi_personalizzati'] as $campo)
                                @php
                                    $nome = 'custom_field['.$campo->id.']';
                                    $chiave = 'custom_field.'.$campo->id;
                                    $idCampo = 'campo-custom-'.$campo->id;
                                    $obbligatorio = $campo->obbligatorio && $campo->tipo_campo !== 'checkbox';
                                @endphp
                                <div class="col-12">
                                    @if ($campo->tipo_campo === 'checkbox')
                                        <div class="form-check">
                                            <input type="checkbox" name="{{ $nome }}" id="{{ $idCampo }}" value="1"
                                                   class="form-check-input @error($chiave) is-invalid @enderror"
                                                   @checked(old($chiave))>
                                            <label for="{{ $idCampo }}" class="form-check-label">{{ $campo->nome_campo }}</label>
                                            @error($chiave)
                                                <div class="invalid-feedback d-block">{{ $message }}</div>
                                            @enderror
                                        </div>
                                    @else
                                        <label for="{{ $idCampo }}" class="form-label">
                                            {{ $campo->nome_campo }}
                                            @if ($obbligatorio)<span class="text-danger">*</span>@endif
                                        </label>
                                        @if ($campo->tipo_campo === 'textarea')
                                            <textarea name="{{ $nome }}" id="{{ $idCampo }}" rows="3"
                                                      class="form-control @error($chiave) is-invalid @enderror"
                                                      @required($obbligatorio)>{{ old($chiave) }}</textarea>
                                        @elseif ($campo->tipo_campo === 'select')
                                            <select name="{{ $nome }}" id="{{ $idCampo }}"
                                                    class="form-select @error($chiave) is-invalid @enderror"
                                                    @required($obbligatorio)>
                                                <option value="">— {{ __('Seleziona —') }}</option>
                                                @foreach (array_filter(array_map('trim', explode("\n", (string) $campo->opzioni))) as $opzione)
                                                    <option value="{{ $opzione }}" @selected(old($chiave) === $opzione)>{{ $opzione }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input type="{{ in_array($campo->tipo_campo, ['email', 'tel', 'number', 'date', 'url'], true) ? $campo->tipo_campo : 'text' }}"
                                                   name="{{ $nome }}" id="{{ $idCampo }}" value="{{ old($chiave) }}"
                                                   class="form-control @error($chiave) is-invalid @enderror"
                                                   @required($obbligatorio)>
                                        @endif
                                        @error($chiave)
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    @endif
                                    @if ($campo->descrizione)
                                        <div class="form-text">{{ $campo->descrizione }}</div>
                                    @endif
                                </div>
                            @endforeach

                            @if (($familiariAmmessi ?? 0) > 0)
                                @include('pubblico.iscrizione._familiari', ['massimo' => $familiariAmmessi])
                            @endif

                            @if ($conAllegati)
                                @include('partials.allegati-modulo-asd', [
                                    'firmatarioPredefinito' => $account !== null ? trim($account->nome.' '.$account->cognome) : null,
                                ])
                            @endif

                            @if ($account === null)
                                <div class="col-12">
                                    <div class="form-check">
                                        <input type="checkbox" name="privacy" id="campo-privacy" value="1"
                                               class="form-check-input @error('privacy') is-invalid @enderror"
                                               @checked(old('privacy')) required>
                                        <label for="campo-privacy" class="form-check-label">
                                            {{ __('Ho letto l\'') }}<a href="{{ app(\App\Services\Moduli\DocumentiModulo::class)->linkInformativa($associazione) }}" target="_blank" rel="noopener">{{ __('informativa sulla privacy') }}</a>
                                            <span class="text-danger">*</span>
                                        </label>
                                        @error('privacy')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                            @endif

                            <div class="col-12">
                                @include('partials.consensi-modulo', ['associazione' => $associazione])
                            </div>

                            <div class="col-12">
                                <button type="submit" class="btn btn-primary w-100">
                                    <i class="bi bi-person-heart me-1"></i> {{ __('Invia la richiesta di iscrizione') }}
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    // f.22: mostra il blocco tutore e marca i campi required quando
    // la data di nascita indica un'età < 18 (il vincolo vero è server-side)
    var dataNascita = document.getElementById('campo-data_nascita');
    var blocco = document.getElementById('blocco-tutore');
    if (!dataNascita || !blocco) return;

    var campi = ['campo-tutore_nome', 'campo-tutore_telefono', 'campo-tutore_email'].map(function (id) {
        return document.getElementById(id);
    });
    // Il codice fiscale del tutore (fase 8) tiene visibile il riquadro, ma non è obbligatorio
    var cfTutore = document.getElementById('campo-tutore_codice_fiscale');

    function isMinorenne() {
        if (!dataNascita.value) return false;
        var nascita = new Date(dataNascita.value);
        if (isNaN(nascita.getTime())) return false;
        var oggi = new Date();
        var eta = oggi.getFullYear() - nascita.getFullYear();
        var m = oggi.getMonth() - nascita.getMonth();
        if (m < 0 || (m === 0 && oggi.getDate() < nascita.getDate())) eta--;
        return eta < 18;
    }

    function aggiorna() {
        var minore = isMinorenne();
        var haValori = campi.concat([cfTutore]).some(function (c) { return c && c.value.trim() !== ''; });
        blocco.classList.toggle('d-none', !minore && !haValori);
        campi.forEach(function (c) { if (c) c.required = minore; });
    }

    dataNascita.addEventListener('change', aggiorna);
    dataNascita.addEventListener('input', aggiorna);
    aggiorna();
})();
</script>
@endpush

@push('scripts')
<script src="{{ asset('assets/js/indirizzo-comuni.js') }}" defer></script>
<script src="{{ asset('assets/js/calcolo-codice-fiscale.js') }}" defer></script>
@if ($modalitaAllegati['firma'] !== 'no')
<script src="{{ asset('assets/js/firma-canvas.js') }}" defer></script>
@endif
@endpush
