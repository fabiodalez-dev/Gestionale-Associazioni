{{--
    Verifica pubblica di ricevute, attestati (#77) e verbali firmati con codice.
    Variabili: $stato (null = modulo vuoto | valido | annullato | non_trovato),
    $documento (?DocumentoVerificabile), $associazione (?Associazione), $inserito (codice digitato).
    Solo l'istantanea salvata all'emissione: nominativo abbreviato, niente codice fiscale.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Verifica documento') }}</title>
    <meta name="theme-color" content="#0D9488">
    <meta name="robots" content="noindex, nofollow">
    <link rel="apple-touch-icon" href="{{ asset('assets/icons/icon-192.png') }}">
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <style>
        body { background-color: #f5f6fa; }
        .verify-card { max-width: 480px; margin: 60px auto; }
        .status-icon { font-size: 4rem; }
        .codice { font-family: monospace; letter-spacing: 1px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="verify-card">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center p-4">

                    @if ($stato === 'valido' || $stato === 'annullato')
                        @if ($stato === 'valido')
                            <i class="bi bi-check-circle-fill status-icon text-success"></i>
                            <h4 class="mt-3 text-success">{{ __('Documento valido') }}</h4>
                        @else
                            <i class="bi bi-slash-circle-fill status-icon text-danger"></i>
                            <h4 class="mt-3 text-danger">{{ __('Documento annullato') }}</h4>
                            <p class="text-muted">
                                {{ __('Il documento con questo codice è stato annullato') }}
                                @if ($documento->annullato_at) {{ __('il :data', ['data' => \App\Support\OraItaliana::di($documento->annullato_at)?->format('d/m/Y')]) }}@endif
                                {{ __('e non è più valido.') }}
                            </p>
                        @endif
                        <hr>
                        <div class="text-start">
                            <p><strong>{{ __('Documento:') }}</strong> {{ $documento->tipo_etichetta }}</p>
                            @if ($associazione)
                                <p><strong>{{ __('Associazione:') }}</strong> {{ $associazione->nome }}</p>
                            @endif
                            @if ($documento->nominativo_abbreviato)
                                <p><strong>{{ __('Intestatario:') }}</strong> {{ $documento->nominativo_abbreviato }}</p>
                            @endif
                            @if (in_array($documento->tipo, ['ricevuta', 'ricevuta_donazione'], true))
                                <p><strong>{{ __('Ricevuta n.:') }}</strong> {{ $documento->riferimento }}</p>
                                @if ($documento->importo !== null)
                                    <p><strong>{{ __('Importo:') }}</strong> &euro; {{ number_format((float) $documento->importo, 2, ',', '.') }}</p>
                                @endif
                                <p><strong>{{ __('Emessa il:') }}</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                            @elseif ($documento->tipo === 'attestato_partecipazione')
                                <p><strong>{{ __('Titolo:') }}</strong> {{ $documento->riferimento }}</p>
                                @if ($documento->ore !== null)
                                    <p><strong>{{ __('Ore:') }}</strong> {{ rtrim(rtrim(number_format((float) $documento->ore, 2, ',', '.'), '0'), ',') }}</p>
                                @endif
                                <p><strong>{{ __('Data:') }}</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                            @elseif ($documento->tipo === 'verbale')
                                @if ($documento->riferimento)<p><strong>{{ __('Verbale n.:') }}</strong> {{ $documento->riferimento }}</p>@endif
                                <p><strong>{{ __('Data della riunione:') }}</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                                <p class="text-break"><strong>{{ __('Impronta del testo firmato:') }}</strong> <span class="codice">{{ $documento->impronta }}</span></p>
                                <p class="small text-muted">{{ __('Confronta l\'impronta con quella stampata sul verbale: se è diversa, il testo non è quello firmato. Se è uguale non basta a provarlo, perché il testo di un PDF si può cambiare: per averne certezza chiedi il verbale all\'associazione.') }}</p>
                            @elseif (in_array($documento->tipo, \App\Models\DocumentoVerificabile::REGISTRI, true))
                                @if ($documento->riferimento)<p><strong>{{ __('Riferimento:') }}</strong> {{ $documento->riferimento }}</p>@endif
                                <p><strong>{{ __('Archiviato il:') }}</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                                <p class="text-break"><strong>{{ __('Impronta SHA-256 del file:') }}</strong> <span class="codice">{{ $documento->impronta }}</span></p>
                                <p class="small text-muted">{{ __('Calcola l\'impronta SHA-256 del PDF che hai ricevuto: se è uguale, il file è quello archiviato dall\'associazione. La data è quella del gestionale, non una marca temporale.') }}</p>
                            @else
                                <p><strong>{{ __('Anno:') }}</strong> {{ $documento->riferimento }}</p>
                                @if ($documento->ore !== null)
                                    <p><strong>{{ __('Ore di volontariato:') }}</strong> {{ rtrim(rtrim(number_format((float) $documento->ore, 2, ',', '.'), '0'), ',') }}</p>
                                @endif
                                <p><strong>{{ __('Rilasciato il:') }}</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                            @endif
                            <p class="mb-0"><strong>{{ __('Codice:') }}</strong> <span class="codice">{{ $documento->codice_formattato }}</span></p>
                        </div>
                        <hr>
                        <a href="{{ route('verifica-documento.show') }}" class="small">{{ __('Verifica un altro codice') }}</a>

                    @else
                        @if ($stato === 'non_trovato')
                            <i class="bi bi-x-circle-fill status-icon text-danger"></i>
                            <h4 class="mt-3 text-danger">{{ __('Codice non trovato') }}</h4>
                            <p class="text-muted">
                                {{ __('Nessun documento corrisponde al codice') }} <span class="codice">{{ $inserito }}</span>.
                                {{ __('Controlla di averlo copiato correttamente.') }}
                            </p>
                        @else
                            <i class="bi bi-patch-check status-icon text-muted"></i>
                            <h4 class="mt-3">{{ __('Verifica documento') }}</h4>
                            <p class="text-muted">
                                {{ __('Inserisci il codice di verifica stampato sulla ricevuta o sull\'attestato, oppure inquadra il QR del documento.') }}
                            </p>
                        @endif

                        <form method="GET" action="{{ route('verifica-documento.show') }}" class="mt-3 text-start">
                            <label for="codice" class="form-label">{{ __('Codice di verifica') }}</label>
                            <input type="text" id="codice" name="codice" class="form-control codice text-uppercase"
                                   placeholder="{{ __('XXXX-XXXX-XXXX') }}" maxlength="20" autocomplete="off" required
                                   value="{{ $inserito }}">
                            <button type="submit" class="btn btn-primary w-100 mt-3">
                                <i class="bi bi-search me-1"></i> {{ __('Verifica') }}
                            </button>
                        </form>
                    @endif

                </div>
            </div>
            <p class="text-center text-muted mt-3 small">{{ __(':nome — Verifica ricevute e attestati', ['nome' => config('app.name')]) }}</p>
        </div>
    </div>
</body>
</html>
