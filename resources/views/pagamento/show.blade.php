<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    @include('partials.robots-meta')
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pagamento Quota — {{ $associazione?->nome ?? 'Associazione' }}</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css') }}" rel="stylesheet">
    <meta name="theme-color" content="#0D9488">
    <style>
        body { background: #f5f5f7; }
        .brand-header { background: #0D9488; color: #fff; }
        .brand-header img { max-height: 56px; }
        .importo-big { font-size: 2.5rem; font-weight: 700; color: #0D9488; }
        .btn-brand { background: #0D9488; border-color: #0D9488; color: #fff; }
        .btn-brand:hover { background: #e56e0a; border-color: #e56e0a; color: #fff; }
    </style>
</head>
<body>
<div class="container py-4" style="max-width: 560px;">
    <div class="card shadow-sm overflow-hidden">
        <div class="brand-header p-4 text-center">
            @if (filled($associazione?->logoUrl()))
                <img src="{{ $associazione->logoUrl('miniatura') }}" alt="{{ $associazione->nome }}" class="mb-2 d-block mx-auto">
            @endif
            <h1 class="h4 mb-0">{{ $associazione?->nome ?? 'Associazione' }}</h1>
            <div class="small opacity-75">Pagamento quota associativa</div>
        </div>
        <div class="card-body p-4">

            @if ($result === 'success')
                {{-- Schermata informativa: la conferma reale arriva dal webhook --}}
                <div class="text-center py-4">
                    <i class="bi bi-check-circle-fill text-success" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">Pagamento completato con successo!</h2>
                    <p class="text-muted">Riceverai una conferma via email.</p>
                    @if ($alreadyPaid)
                        <a href="{{ $link['ricevuta'] }}" class="btn btn-outline-secondary mt-2">
                            <i class="bi bi-file-earmark-pdf me-1"></i>Scarica ricevuta
                        </a>
                    @endif
                </div>
            @elseif ($tokenExpired && ! $alreadyPaid)
                <div class="text-center py-4">
                    <i class="bi bi-hourglass-bottom text-warning" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">Link scaduto</h2>
                    <p class="text-muted">Questo link di pagamento non è più valido.<br>Contatta l'associazione per un nuovo link.</p>
                </div>
            @elseif ($alreadyPaid)
                <div class="text-center py-4">
                    <i class="bi bi-check-circle text-success" style="font-size: 4rem;"></i>
                    <h2 class="h5 mt-3">Pagamento già effettuato</h2>
                    <p class="text-muted">Questa quota risulta già pagata.</p>
                    <a href="{{ $link['ricevuta'] }}" class="btn btn-outline-secondary mt-2">
                        <i class="bi bi-file-earmark-pdf me-1"></i>Scarica ricevuta
                    </a>
                </div>
            @else
                @if ($result === 'cancel')
                    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i>Pagamento annullato. Puoi riprovare quando vuoi.</div>
                @endif
                @include('partials.sessione-scaduta')
                @if (session('checkout_error'))
                    <div class="alert alert-danger">{{ session('checkout_error') }}</div>
                @endif

                <dl class="row mb-4">
                    <dt class="col-4 text-muted">Socio</dt>
                    <dd class="col-8">{{ $socio ? trim($socio->nome.' '.$socio->cognome) : '—' }}</dd>
                    <dt class="col-4 text-muted">Tipo</dt>
                    <dd class="col-8">{{ $quota->tipo }}</dd>
                    <dt class="col-4 text-muted">Anno</dt>
                    <dd class="col-8">{{ $quota->annoScritto() }}</dd>
                </dl>

                <div class="text-center mb-4">
                    <div class="importo-big">{{ $valuta }} {{ number_format((float) $quota->importo, 2, ',', '.') }}</div>
                    @if ($quota->importo_pieno !== null)
                        <div class="small text-muted">Invece di {{ $valuta }} {{ number_format((float) $quota->importo_pieno, 2, ',', '.') }}: {{ $quota->riduzione_motivo }}</div>
                    @endif
                    @if ($codiciAttivi)
                        <form method="POST" action="{{ $link['codice'] }}" class="input-group input-group-sm mx-auto mt-3" style="max-width: 280px;">
                            @csrf
                            <label class="visually-hidden" for="codice">Codice sconto</label>
                            <input type="text" class="form-control @error('codice') is-invalid @enderror" id="codice" name="codice" maxlength="40" placeholder="Codice sconto" required>
                            <button type="submit" class="btn btn-outline-secondary">Applica</button>
                        </form>
                        @error('codice')<div class="small text-danger mt-1" role="alert">{{ $message }}</div>@enderror
                    @endif
                </div>

                @if ($hasStripe || $hasPayPal || $hasSatispay)
                    <div class="d-grid gap-2">
                        @if ($hasStripe)
                            <form method="POST" action="{{ $link['checkout'] }}">
                                @csrf
                                <input type="hidden" name="gateway" value="stripe">
                                <button type="submit" class="btn btn-brand btn-lg w-100">
                                    <i class="bi bi-credit-card me-2"></i>Paga con Carta (Stripe)
                                </button>
                            </form>
                        @endif
                        @if ($hasPayPal)
                            <form method="POST" action="{{ $link['checkout'] }}">
                                @csrf
                                <input type="hidden" name="gateway" value="paypal">
                                <button type="submit" class="btn btn-primary btn-lg w-100">
                                    <i class="bi bi-paypal me-2"></i>Paga con PayPal
                                </button>
                            </form>
                        @endif
                        @if ($hasSatispay)
                            <form method="POST" action="{{ $link['checkout'] }}">
                                @csrf
                                <input type="hidden" name="gateway" value="satispay">
                                <button type="submit" class="btn btn-outline-danger btn-lg w-100">Paga con Satispay</button>
                            </form>
                        @endif
                    </div>
                @elseif ($bonifico === null)
                    <div class="alert alert-warning mb-0">
                        <i class="bi bi-exclamation-triangle me-1"></i>Nessun metodo di pagamento online configurato. Contatta l'associazione.
                    </div>
                @endif

                @if ($bonifico !== null)
                    <section class="border rounded p-3 mt-3" data-bonifico>
                        <h2 class="h6"><i class="bi bi-bank me-1"></i>Paga con bonifico</h2>
                        <div class="row g-3 align-items-center">
                            <dl class="col-sm-7 mb-0 small">
                                <dt>IBAN</dt><dd class="font-monospace">{{ \App\Services\Pagamenti\BonificoQuota::leggibile($bonifico['iban']) }}</dd>
                                <dt>Intestatario</dt><dd>{{ $bonifico['intestatario'] }}</dd>
                                <dt>Causale</dt><dd class="mb-0">{{ $bonifico['causale'] }}</dd>
                            </dl>
                            <div class="col-sm-5 text-center">
                                <img src="{{ $qrBonifico }}" alt="QR del bonifico" class="img-fluid bg-white" style="max-width: 180px;">
                            </div>
                        </div>
                        <p class="small text-muted mb-0 mt-2">Copia la causale così com'è: il codice all'inizio collega il bonifico alla quota. Il QR si legge dalle app bancarie che accettano i bonifici da QR. La quota risulta pagata quando l'associazione riceve il bonifico.</p>
                    </section>
                @endif
            @endif
        </div>
        <div class="card-footer text-center small text-muted">
            &copy; {{ \App\Support\OraItaliana::oggi()->year }} {{ $associazione?->nome ?? '' }} — Pagamento sicuro
        </div>
    </div>
</div>
</body>
</html>
