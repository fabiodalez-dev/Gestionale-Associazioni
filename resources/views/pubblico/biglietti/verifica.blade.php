<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Verifica Biglietto') }}</title>
    <meta name="theme-color" content="#0D9488">
    <link rel="apple-touch-icon" href="{{ asset('assets/icons/icon-192.png') }}">
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <style>
        body { background-color: #f5f6fa; }
        .verify-card { max-width: 480px; margin: 60px auto; }
        .status-icon { font-size: 4rem; }
    </style>
</head>
<body>
    <div class="container">
        <div class="verify-card">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center p-4">

                    @if ($stato === 'valida')
                        <i class="bi bi-check-circle-fill status-icon text-success"></i>
                        <h4 class="mt-3 text-success">{{ __('Biglietto valido') }}</h4>
                        <hr>
                        <div class="text-start">
                            <p><strong>{{ __('Associazione:') }}</strong> {{ $prenotazione->associazione?->nome }}</p>
                            <p><strong>{{ __('Evento:') }}</strong> {{ $prenotazione->evento?->titolo }}</p>
                            <p><strong>{{ __('Data:') }}</strong> {{ $prenotazione->evento?->data_evento?->format('d/m/Y H:i') }}</p>
                            @if ($prenotazione->evento?->luogo)
                                <p><strong>{{ __('Luogo:') }}</strong> {{ $prenotazione->evento->luogo }}</p>
                            @endif
                            <p><strong>{{ __('Intestatario:') }}</strong> {{ $nominativo }}</p>
                            <p><strong>{{ __('Posti:') }}</strong> {{ $prenotazione->posti }}</p>
                            @if ($prenotazione->checkin_at !== null)
                                {{-- Ingresso già iniziato (es. il socio con la tessera): restano gli altri posti --}}
                                <p><strong>{{ __('Posti ancora da far entrare:') }}</strong> {{ $prenotazione->postiDaEntrare() }}
                                    <span class="text-muted small">({{ __('già entrati: :posti, alle :ora', ['posti' => $prenotazione->posti_entrati, 'ora' => \App\Support\OraItaliana::di($prenotazione->checkin_at)?->format('H:i')]) }})</span>
                                </p>
                            @endif
                            <p><strong>{{ __('Codice:') }}</strong> {{ $prenotazione->codice }}</p>
                        </div>

                    @elseif ($stato === 'gia_usato')
                        <i class="bi bi-exclamation-circle-fill status-icon text-warning"></i>
                        <h4 class="mt-3 text-warning">{{ __('Biglietto già utilizzato') }}</h4>
                        <p class="text-muted">
                            {{ __('Check-in effettuato alle') }} <strong>{{ \App\Support\OraItaliana::di($prenotazione->checkin_at)?->format('H:i') }}</strong>
                            {{ __('del :data.', ['data' => \App\Support\OraItaliana::di($prenotazione->checkin_at)?->format('d/m/Y')]) }}
                        </p>
                        <hr>
                        <div class="text-start">
                            <p><strong>{{ __('Evento:') }}</strong> {{ $prenotazione->evento?->titolo }}</p>
                            <p><strong>{{ __('Intestatario:') }}</strong> {{ $nominativo }}</p>
                            <p><strong>{{ __('Posti:') }}</strong> {{ $prenotazione->posti }}</p>
                            <p><strong>{{ __('Codice:') }}</strong> {{ $prenotazione->codice }}</p>
                        </div>

                    @else
                        <i class="bi bi-x-circle-fill status-icon text-danger"></i>
                        <h4 class="mt-3 text-danger">{{ __('Biglietto non valido') }}</h4>
                        <p class="text-muted">{{ $motivo }}</p>
                        @if ($prenotazione !== null)
                            <hr>
                            <div class="text-start">
                                <p><strong>{{ __('Evento:') }}</strong> {{ $prenotazione->evento?->titolo }}</p>
                                <p><strong>{{ __('Codice:') }}</strong> {{ $prenotazione->codice }}</p>
                            </div>
                        @endif
                    @endif

                </div>
            </div>
            <p class="text-center text-muted mt-3 small">{{ __(':nome — Sistema di verifica biglietti', ['nome' => config('app.name')]) }}</p>
        </div>
    </div>
</body>
</html>
