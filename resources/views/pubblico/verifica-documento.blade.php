{{--
    Verifica pubblica di ricevute e attestati (#77).
    Variabili: $stato (null = modulo vuoto | valido | annullato | non_trovato),
    $documento (?DocumentoVerificabile), $associazione (?Associazione), $inserito (codice digitato).
    Solo l'istantanea salvata all'emissione: nominativo abbreviato, niente codice fiscale.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifica documento</title>
    <meta name="theme-color" content="#0D9488">
    <meta name="robots" content="noindex, nofollow">
    <link rel="apple-touch-icon" href="{{ asset('assets/icons/icon-192.png') }}">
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
                            <h4 class="mt-3 text-success">Documento valido</h4>
                        @else
                            <i class="bi bi-slash-circle-fill status-icon text-danger"></i>
                            <h4 class="mt-3 text-danger">Documento annullato</h4>
                            <p class="text-muted">
                                Il documento con questo codice è stato annullato
                                @if ($documento->annullato_at) il {{ $documento->annullato_at->format('d/m/Y') }}@endif
                                e non è più valido.
                            </p>
                        @endif
                        <hr>
                        <div class="text-start">
                            <p><strong>Documento:</strong> {{ $documento->tipo_etichetta }}</p>
                            @if ($associazione)
                                <p><strong>Associazione:</strong> {{ $associazione->nome }}</p>
                            @endif
                            @if ($documento->nominativo_abbreviato)
                                <p><strong>Intestatario:</strong> {{ $documento->nominativo_abbreviato }}</p>
                            @endif
                            @if ($documento->tipo === 'ricevuta')
                                <p><strong>Ricevuta n.:</strong> {{ $documento->riferimento }}</p>
                                @if ($documento->importo !== null)
                                    <p><strong>Importo:</strong> &euro; {{ number_format((float) $documento->importo, 2, ',', '.') }}</p>
                                @endif
                                <p><strong>Emessa il:</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                            @else
                                <p><strong>Anno:</strong> {{ $documento->riferimento }}</p>
                                @if ($documento->ore !== null)
                                    <p><strong>Ore di volontariato:</strong> {{ rtrim(rtrim(number_format((float) $documento->ore, 2, ',', '.'), '0'), ',') }}</p>
                                @endif
                                <p><strong>Rilasciato il:</strong> {{ $documento->data_documento?->format('d/m/Y') }}</p>
                            @endif
                            <p class="mb-0"><strong>Codice:</strong> <span class="codice">{{ $documento->codice_formattato }}</span></p>
                        </div>
                        <hr>
                        <a href="{{ route('verifica-documento.show') }}" class="small">Verifica un altro codice</a>

                    @else
                        @if ($stato === 'non_trovato')
                            <i class="bi bi-x-circle-fill status-icon text-danger"></i>
                            <h4 class="mt-3 text-danger">Codice non trovato</h4>
                            <p class="text-muted">
                                Nessun documento corrisponde al codice <span class="codice">{{ $inserito }}</span>.
                                Controlla di averlo copiato correttamente.
                            </p>
                        @else
                            <i class="bi bi-patch-check status-icon text-muted"></i>
                            <h4 class="mt-3">Verifica documento</h4>
                            <p class="text-muted">
                                Inserisci il codice di verifica stampato sulla ricevuta o sull'attestato,
                                oppure inquadra il QR del documento.
                            </p>
                        @endif

                        <form method="GET" action="{{ route('verifica-documento.show') }}" class="mt-3 text-start">
                            <label for="codice" class="form-label">Codice di verifica</label>
                            <input type="text" id="codice" name="codice" class="form-control codice text-uppercase"
                                   placeholder="XXXX-XXXX-XXXX" maxlength="20" autocomplete="off" required
                                   value="{{ $inserito }}">
                            <button type="submit" class="btn btn-primary w-100 mt-3">
                                <i class="bi bi-search me-1"></i> Verifica
                            </button>
                        </form>
                    @endif

                </div>
            </div>
            <p class="text-center text-muted mt-3 small">{{ config('app.name') }} &mdash; Verifica ricevute e attestati</p>
        </div>
    </div>
</body>
</html>
