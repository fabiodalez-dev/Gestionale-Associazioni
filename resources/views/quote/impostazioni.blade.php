@extends('layouts.app')

@section('title', 'Impostazioni Pagamenti')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-gear me-2"></i>Impostazioni Pagamenti</h1>
    <a href="{{ route('quote.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Torna alle quote</a>
</div>

<form method="POST" action="{{ route('quote.impostazioni.update') }}">
    @csrf
    @method('PUT')

    <div class="row">
        {{-- Stripe --}}
        <div class="col-lg-6 mb-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-credit-card me-2"></i><strong>Stripe</strong></span>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" name="stripe_enabled" value="1" id="stripeEnabled"
                               @checked(old('stripe_enabled', $settings?->stripe_enabled))>
                        <label class="form-check-label" for="stripeEnabled">Abilitato</label>
                    </div>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="stripePk">Publishable key</label>
                        <input type="text" class="form-control" id="stripePk" name="stripe_publishable_key"
                               value="{{ old('stripe_publishable_key', $settings?->stripe_publishable_key) }}" placeholder="pk_live_...">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="stripeSk">Secret key</label>
                        <input type="password" class="form-control" id="stripeSk" name="stripe_secret_key"
                               placeholder="{{ filled($settings?->stripe_secret_key) ? '••••••••  (salvata — lascia vuoto per non modificare)' : 'sk_live_...' }}" autocomplete="new-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="stripeWh">Webhook signing secret</label>
                        <input type="password" class="form-control" id="stripeWh" name="stripe_webhook_secret"
                               placeholder="{{ filled($settings?->stripe_webhook_secret) ? '••••••••  (salvata — lascia vuoto per non modificare)' : 'whsec_...' }}" autocomplete="new-password">
                    </div>
                    <p class="small text-muted mb-0">
                        Endpoint webhook da configurare su Stripe:<br>
                        <code>{{ $stripeWebhookUrl }}</code> (evento <code>checkout.session.completed</code>)
                    </p>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="stripe_ricorrenti" value="1" id="stripeRicorrenti" aria-describedby="stripeRicorrentiAiuto"
                               @checked(old('stripe_ricorrenti', $settings?->stripe_ricorrenti))>
                        <label class="form-check-label" for="stripeRicorrenti">Accetta donazioni ricorrenti</label>
                        <div class="form-text" id="stripeRicorrentiAiuto">Prima aggiungi allo stesso endpoint gli eventi <code>invoice.paid</code> e <code>customer.subscription.deleted</code>. Senza, Stripe addebita ogni mese ma qui non arriva né la donazione né la ricevuta. Serve anche il signing secret. Se spegni l'opzione, le donazioni già attive continuano.</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- PayPal --}}
        <div class="col-lg-6 mb-4">
            <div class="card h-100">
                @if ($settings?->paypal_enabled && blank($settings?->paypal_webhook_id))
                    <div class="alert alert-warning rounded-0 mb-0 small">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        PayPal è abilitato ma manca il <strong>Webhook ID</strong>: i webhook non possono essere verificati, quindi PayPal non viene proposto ai paganti finché non lo inserisci (lo trovi nella dashboard PayPal Developer, sezione Webhooks).
                    </div>
                @endif
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-paypal me-2"></i><strong>PayPal</strong></span>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" name="paypal_enabled" value="1" id="paypalEnabled"
                               @checked(old('paypal_enabled', $settings?->paypal_enabled))>
                        <label class="form-check-label" for="paypalEnabled">Abilitato</label>
                    </div>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="paypalClientId">Client ID</label>
                        <input type="text" class="form-control" id="paypalClientId" name="paypal_client_id"
                               value="{{ old('paypal_client_id', $settings?->paypal_client_id) }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="paypalSecret">Client secret</label>
                        <input type="password" class="form-control" id="paypalSecret" name="paypal_client_secret"
                               placeholder="{{ filled($settings?->paypal_client_secret) ? '••••••••  (salvata — lascia vuoto per non modificare)' : '' }}" autocomplete="new-password">
                    </div>
                    <div class="row">
                        <div class="col-6 mb-3">
                            <label class="form-label" for="paypalMode">Ambiente</label>
                            <select class="form-select" id="paypalMode" name="paypal_mode">
                                <option value="sandbox" @selected(old('paypal_mode', $settings?->paypal_mode ?? 'sandbox') === 'sandbox')>Sandbox</option>
                                <option value="live" @selected(old('paypal_mode', $settings?->paypal_mode) === 'live')>Live</option>
                            </select>
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label" for="paypalWebhookId">Webhook ID <span class="text-danger" title="Obbligatorio se PayPal è abilitato">*</span></label>
                            <input type="text" class="form-control @error('paypal_webhook_id') is-invalid @enderror" id="paypalWebhookId" name="paypal_webhook_id"
                                   value="{{ old('paypal_webhook_id', $settings?->paypal_webhook_id) }}">
                            @error('paypal_webhook_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Obbligatorio se PayPal è abilitato: senza Webhook ID la firma dei webhook non è verificabile e i pagamenti PayPal vengono rifiutati.</div>
                        </div>
                    </div>
                    <p class="small text-muted mb-0">
                        Endpoint webhook da configurare su PayPal:<br>
                        <code>{{ $paypalWebhookUrl }}</code> (evento <code>CHECKOUT.ORDER.APPROVED</code>)
                    </p>
                </div>
            </div>
        </div>
    </div>

    {{-- Satispay --}}
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Satispay</strong>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" name="satispay_enabled" value="1" id="satispayEnabled" @checked(old('satispay_enabled', $settings?->satispay_enabled))>
                <label class="form-check-label" for="satispayEnabled">Abilitato</label>
            </div>
        </div>
        <div class="card-body row g-3">
            <div class="col-md-6">
                <label class="form-label" for="satispayCodice">Codice di attivazione</label>
                <input type="text" class="form-control @error('satispay_codice') is-invalid @enderror" id="satispayCodice" name="satispay_codice" maxlength="20" autocomplete="off">
                @error('satispay_codice')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">{{ $settings?->haChiaviSatispay() ? 'Collegato: scrivi un codice nuovo solo per collegarlo di nuovo.' : 'Si crea nella dashboard di Satispay Business e vale una volta sola.' }}</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="satispayMode">Ambiente</label>
                <select class="form-select" id="satispayMode" name="satispay_mode">
                    <option value="live" @selected(old('satispay_mode', $settings?->satispay_mode ?? 'live') === 'live')>Reale</option>
                    <option value="sandbox" @selected(old('satispay_mode', $settings?->satispay_mode) === 'sandbox')>Prova</option>
                </select>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Bonifico</strong>
            <div class="form-check form-switch mb-0">
                <input type="hidden" name="bonifico_attivo" value="0">
                <input class="form-check-input" type="checkbox" name="bonifico_attivo" value="1" id="bonificoAttivo" @checked(old('bonifico_attivo', $bonifico->attivo))>
                <label class="form-check-label" for="bonificoAttivo">Mostra le coordinate</label>
            </div>
        </div>
        <div class="card-body row g-3">
            <div class="col-md-6">
                <label class="form-label" for="bonificoIban">IBAN</label>
                <input type="text" class="form-control @error('bonifico_iban') is-invalid @enderror" id="bonificoIban" name="bonifico_iban" maxlength="42" value="{{ old('bonifico_iban', $bonifico->iban) }}">
                @error('bonifico_iban')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label class="form-label" for="bonificoIntestatario">Intestatario</label>
                <input type="text" class="form-control" id="bonificoIntestatario" name="bonifico_intestatario" maxlength="70" value="{{ old('bonifico_intestatario', $bonifico->intestatario) }}" placeholder="Nome dell'associazione">
            </div>
            <div class="col-12 form-text">La pagina di pagamento della quota mostra IBAN, causale e QR; la stessa causale compare nei solleciti, nei promemoria e nelle lettere con i testi già pronti; nei modelli che hai riscritto aggiungi <code>{BONIFICO}</code>. Il codice nella causale fa abbinare il bonifico quando importi l'estratto conto.</div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Rimborsi online</strong>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" name="rimborsi_online" value="1" id="rimborsiOnline" @checked(old('rimborsi_online', $settings?->rimborsi_online)) aria-describedby="rimborsiOnlineAiuto">
                <label class="form-check-label" for="rimborsiOnline">Attivi</label>
            </div>
        </div>
        <div class="card-body" id="rimborsiOnlineAiuto">
            <p>In «Rimborsi degli eventi» compare il pulsante per restituire il denaro con Stripe, PayPal o Satispay, a chi aveva pagato così. Lo può usare chi registra i movimenti in prima nota, e il denaro parte subito.</p>
            <p class="mb-0"><strong>Non è ancora stato provato con conti veri.</strong> Prima di usarlo sul serio fai una prova con un pagamento di pochi euro e controlla che il rimborso compaia nella dashboard del gateway. Le commissioni del pagamento di solito non vengono restituite.</p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><strong>Opzioni generali</strong></div>
        <div class="card-body">
            <div class="row align-items-end">
                <div class="col-md-3 mb-3">
                    <label class="form-label" for="valuta">Valuta (ISO 4217)</label>
                    <input type="text" class="form-control" id="valuta" name="valuta" maxlength="3"
                           value="{{ old('valuta', $settings?->valuta ?? 'EUR') }}">
                    @error('valuta')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-9 mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="auto_attivazione_pagamento" value="1" id="autoAttivazione"
                               @checked(old('auto_attivazione_pagamento', $settings?->auto_attivazione_pagamento ?? true))>
                        <label class="form-check-label" for="autoAttivazione">
                            Attiva automaticamente il socio "In Attesa di Pagamento" dopo il pagamento online (con generazione tessera)
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva impostazioni</button>
</form>
@endsection
