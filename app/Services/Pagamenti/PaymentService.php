<?php

namespace App\Services\Pagamenti;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\PagamentoDaVerificare;
use App\Models\PagamentoPrenotazione;
use App\Models\PagamentoSatispay;
use App\Models\PaymentGatewaySetting;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Quote\BenvenutoSocioNotification;
use App\Notifications\Quote\PagamentoQuotaNotification;
use App\Notifications\Quote\RicevutaQuotaNotification;
use App\Notifications\Quote\RiepilogoPagamentoUnicoNotification;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Economia\DonazioneService;
use App\Services\Economia\DonazioniRicorrenti;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\SatispayGateway;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Services\Prenotazioni\Contracts\GestiscePagamentoPrenotazione;
use App\Services\Quote\AttivitaPagate;
use App\Services\Quote\CalcoloQuota;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TesseraIssuer;
use App\Support\ModalitaAsdAttiva;
use App\Support\OraItaliana;
use App\Support\RilanciaConflitti;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orchestratore pagamenti (parità con includes/PaymentService.php legacy):
 * token/link di pagamento, checkout Stripe/PayPal su Pagabile (quote e
 * prenotazioni), webhook con dispatch per tipo (default 'quota' per
 * retrocompatibilità con le sessioni in volo), post-pagamento quota
 * (auto-attivazione socio + tessera + notifiche), helper createQuotaForSocio.
 */
class PaymentService
{
    use RilanciaConflitti;

    public const TOKEN_EXPIRY_HOURS = 72;

    /**
     * Dopo un pagamento online il token del link pubblico resta valido al
     * massimo per questa finestra: il tempo di tornare dal gateway e
     * scaricare la ricevuta. Poi la ricevuta è disponibile solo dall'area
     * riservata (e via email), non più da un link che gira in chiaro.
     */
    public const TOKEN_GRACE_AFTER_PAYMENT_HOURS = 1;

    /** Durata della deduplica per id evento dei webhook Stripe. */
    public const WEBHOOK_DEDUP_TTL_HOURS = 24;

    /**
     * Tentativi della transazione di onPaymentCompleted su deadlock o riga
     * cambiata dopo lo snapshot (1213/1020).
     */
    private const TENTATIVI_PAGAMENTO = 3;

    public function __construct(
        protected StripeGatewayInterface $stripe,
        protected PayPalGatewayInterface $paypal,
        protected GestiscePagamentoPrenotazione $prenotazioni,
    ) {}

    // ------------------------------------------------------------------
    // Token / link pubblico
    // ------------------------------------------------------------------

    /**
     * Genera (sovrascrivendo l'eventuale precedente) il token monouso
     * per il link di pagamento pubblico: 64 char esadecimali, scadenza 72h.
     */
    public function generatePaymentToken(Quota $quota, int $expiryHours = self::TOKEN_EXPIRY_HOURS): string
    {
        $token = bin2hex(random_bytes(32));

        $quota->forceFill([
            'payment_token' => $token,
            'payment_token_expires' => now()->addHours($expiryHours),
        ])->save();

        return $token;
    }

    public function paymentUrl(Quota $quota): ?string
    {
        if (blank($quota->payment_token)) {
            return null;
        }

        return route('pagamento.show', ['token' => $quota->payment_token]);
    }

    // ------------------------------------------------------------------
    // Pagamento manuale (offline)
    // ------------------------------------------------------------------

    /**
     * Registra un pagamento offline (contanti, bonifico, carta, altro).
     * Parità legacy: aggiorna solo data_pagamento + metodo_pagamento,
     * logga l'attività socio e notifica best-effort. Come per il pagamento
     * online, il socio già attivo ottiene la tessera dell'anno della quota.
     */
    /**
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante  chi ha pagato, per la ricevuta (modalità ASD/SSD)
     */
    public function registerOfflinePayment(Quota $quota, string $metodo, string $dataPagamento, ?Utente $utente = null, ?array $pagante = null): void
    {
        // Issue #62: il controllo "già pagata" sta sotto lock, così due
        // operatori con la pagina non aggiornata non registrano due volte
        // (il secondo sovrascriverebbe data e metodo del primo)
        DB::transaction(function () use ($quota, $metodo, $dataPagamento, $pagante): void {
            AttivitaPagate::blocca($quota);
            /** @var Quota $bloccata */
            $bloccata = Quota::allTenants()->lockForUpdate()->findOrFail($quota->id);

            if ($bloccata->isPagata()) {
                throw new QuotaGiaPagataException($bloccata);
            }

            $quota->forceFill([
                'data_pagamento' => $dataPagamento,
                'metodo_pagamento' => $metodo,
                'pagata_da_account_id' => null,
                // Il pagante resta con il pagamento: se l'emissione best-effort
                // fallisce, o un download la anticipa, la ricevuta lo ritrova
                'pagante_nome' => filled($pagante['nome'] ?? null) ? (string) $pagante['nome'] : null,
                'pagante_codice_fiscale' => filled($pagante['nome'] ?? null) && filled($pagante['codice_fiscale'] ?? null) ? (string) $pagante['codice_fiscale'] : null,
            ])->save();
        });

        $socio = $quota->socio()->withTrashed()->first();

        if ($socio !== null) {
            $this->logSocioActivity(
                $socio,
                'Pagamento Quota',
                sprintf('Pagata quota di €%s per l\'anno %s (%s).', number_format((float) $quota->importo, 2, ',', '.'), $quota->annoScritto(), $metodo),
                $utente
            );

            $this->emettiTesseraRinnovoBestEffort($socio, $quota);
        }

        $this->completaPagamentoOffline($quota, $socio, $pagante);
    }

    /**
     * Un incasso registrato da un'automazione (#374): come al banco, e in più
     * attiva chi aspettava solo di pagare, con la stessa impostazione dei
     * pagamenti online, perché nessun operatore aprirà la sua scheda.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante
     * @return bool vero se il socio è diventato attivo
     */
    public function registraIncassoAutomatico(Quota $quota, string $metodo, string $dataPagamento, ?Utente $utente = null, ?array $pagante = null): bool
    {
        $anno = ModalitaAsdAttiva::annoSociale($quota->associazione_id)->corrente();

        return DB::transaction(function () use ($quota, $metodo, $dataPagamento, $utente, $pagante, $anno): bool {
            // Stesso ordine del pagamento online: attività, quota, socio, contatore delle tessere
            AttivitaPagate::blocca($quota);
            Quota::allTenants()->lockForUpdate()->findOrFail($quota->id);
            $socio = Socio::allTenants()->withTrashed()->lockForUpdate()->find($quota->socio_id);
            $this->bloccaContatoreTessere($quota, $socio, $anno);

            $this->registerOfflinePayment($quota, $metodo, $dataPagamento, $utente, $pagante);
            if ($socio === null || ! $this->attivaDopoPagamento($socio, $quota, $anno, "Socio attivato dopo il pagamento ({$metodo}) registrato in automatico.")) {
                return false;
            }
            $this->notifyBestEffort($socio, new BenvenutoSocioNotification($socio));

            return true;
        }, self::TENTATIVI_PAGAMENTO);
    }

    /**
     * Attiva il socio in attesa che ha pagato la quota sociale e gli dà la
     * tessera dell'anno, se l'associazione l'ha scelto. Pagare un corso o un
     * carnet non rende socio (modalità ASD, issue #83).
     */
    private function attivaDopoPagamento(Socio $socio, Quota $quota, int $anno, string $descrizione): bool
    {
        if (PaymentGatewaySetting::forTenant($quota->associazione_id)?->auto_attivazione_pagamento !== true
            || $socio->trashed() || ! $quota->isAssociativa() || $socio->stato !== Socio::STATO_IN_ATTESA_DI_PAGAMENTO) {
            return false;
        }
        $socio->forceFill([
            'stato' => Socio::STATO_ATTIVO,
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
        ])->save();
        $this->logSocioActivity($socio, 'Attivazione automatica', $descrizione);
        $this->createTesseraForSocio($socio, $anno);

        return true;
    }

    /**
     * Contatore delle tessere dell'anno che il pagamento può emettere (rinnovo
     * del socio attivo o attivazione di quello in attesa), bloccato subito
     * dopo il socio e prima di ogni lettura non bloccante: l'attesa dietro i
     * pagamenti concorrenti avviene prima che nasca lo snapshot, quindi con
     * innodb_snapshot_isolation (MariaDB ≥ 11.6) il contatore aggiornato da
     * loro non dà 1020. Solo la quota sociale emette tessere (issue #83): una
     * quota di corso, carnet o centro estivo non blocca nessun contatore.
     */
    private function bloccaContatoreTessere(Quota $quota, ?Socio $socio, int $annoAttivazione): void
    {
        $anno = match ($socio?->trashed() === false && $quota->isAssociativa() ? $socio->stato : null) {
            Socio::STATO_ATTIVO => (int) $quota->anno,
            Socio::STATO_IN_ATTESA_DI_PAGAMENTO => $annoAttivazione,
            default => null,
        };
        if ($anno !== null) {
            app(TesseraIssuer::class)->bloccaContatore($quota->associazione_id, $anno);
        }
    }

    /**
     * Pagamento manuale registrato comunque su una quota già pagata (issue
     * #62, conferma esplicita dell'operatore): la quota resta com'è, nessuna
     * seconda ricevuta né movimento; nasce un PagamentoDaVerificare.
     *
     * Idempotente: senza transaction_id il vincolo unico non aiuta, quindi
     * sotto lock della quota un doppio clic o un reinvio del form (stessa
     * quota, stesso metodo, stessa data, ancora da verificare) restituisce il
     * record già creato invece di aggiungerne un secondo.
     */
    public function registraPagamentoDoppioManuale(Quota $quota, string $metodo, string $dataPagamento, ?Utente $utente = null, ?string $nota = null): PagamentoDaVerificare
    {
        $ricevutoIl = Carbon::parse($dataPagamento)->startOfDay();

        [$record, $nuovo] = DB::transaction(function () use ($quota, $metodo, $ricevutoIl, $utente, $nota): array {
            Quota::ovunque()->whereKey($quota->getKey())->lockForUpdate()->first();

            $esistente = PagamentoDaVerificare::query()->withoutGlobalScopes()
                ->where('quota_id', $quota->id)
                ->where('gateway', $metodo)
                ->whereNull('transaction_id')
                ->where('ricevuto_il', $ricevutoIl)
                ->where('stato', PagamentoDaVerificare::STATO_DA_VERIFICARE)
                ->first();

            if ($esistente !== null) {
                return [$esistente, false];
            }

            return [PagamentoDaVerificare::query()->create([
                'associazione_id' => $quota->associazione_id,
                'quota_id' => $quota->id,
                'socio_id' => $quota->socio_id,
                'gateway' => $metodo,
                'transaction_id' => null,
                'importo' => $quota->importo,
                'ricevuto_il' => $ricevutoIl,
                'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
                'nota' => $nota,
                'registrato_da' => $utente?->id,
            ]), true];
        });

        if (! $nuovo) {
            return $record;
        }

        $socio = $quota->socio()->withTrashed()->first();
        if ($socio !== null) {
            $this->logSocioActivity(
                $socio,
                'Pagamento doppio da verificare',
                sprintf('Secondo pagamento (%s) registrato sulla quota %s già pagata: da verificare.', $metodo, $quota->annoScritto()),
                $utente
            );
        }

        return $record;
    }

    /**
     * Effetti di un incasso offline già registrato sulla quota: notifica di
     * pagamento, ricevuta numerata (f.21) e movimento di prima nota (f.13).
     * Condiviso da registerOfflinePayment e dalla conferma del pagamento
     * della pre-iscrizione allo sportello. Tutto best-effort e idempotente.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante
     */
    public function completaPagamentoOffline(Quota $quota, ?Socio $socio, ?array $pagante = null): void
    {
        if ($socio !== null) {
            $this->notifyBestEffort($socio, new PagamentoQuotaNotification($quota->fresh() ?? $quota));
        }

        // Ricevuta numerata per anno (f.21): emissione + email best-effort
        $this->emettiRicevutaBestEffort($quota->id, $pagante);

        // Prima nota (f.13 piano "Gestione 2"): movimento automatico
        // di entrata, idempotente e best-effort
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
    }

    /**
     * Rinnovo (f.1 piano Vita sociale): un socio GIÀ attivo che paga la quota
     * di un anno ottiene la tessera di quell'anno emessa se assente
     * (idempotente, best-effort: un errore di emissione non invalida il
     * pagamento registrato).
     */
    protected function emettiTesseraRinnovoBestEffort(Socio $socio, Quota $quota): void
    {
        // Solo la quota sociale emette la tessera: corsi, carnet e centri
        // estivi (modalità ASD, issue #83) non sono un rinnovo
        if (! $quota->isAssociativa() || ! $socio->isAttivo() || $socio->trashed()) {
            return;
        }

        try {
            app(TesseraIssuer::class)->emettiSeAssente($socio, (int) $quota->anno);
        } catch (\Throwable $e) {
            // Dentro una transazione esterna (es. onPaymentCompleted) il
            // pagamento fallisce in modo esplicito e il webhook viene ritentato
            $this->rilanciaConflitto($e);

            Log::warning('PaymentService: emissione tessera di rinnovo fallita', [
                'socio_id' => $socio->id,
                'quota_id' => $quota->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Checkout
    // ------------------------------------------------------------------

    public function createStripeCheckout(Quota $quota, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->stripeCheckoutFor($quota, $returnUrl, $cancelUrl);
    }

    public function createPayPalOrder(Quota $quota, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->payPalOrderFor($quota, $returnUrl, $cancelUrl);
    }

    public function createStripeCheckoutPrenotazione(Prenotazione|PagamentoPrenotazione $prenotazione, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->stripeCheckoutFor($prenotazione, $returnUrl, $cancelUrl);
    }

    public function createPayPalOrderPrenotazione(Prenotazione|PagamentoPrenotazione $prenotazione, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->payPalOrderFor($prenotazione, $returnUrl, $cancelUrl);
    }

    public function createStripeCheckoutDonazione(Donazione $donazione, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->stripeCheckoutFor($donazione, $returnUrl, $cancelUrl);
    }

    public function createPayPalOrderDonazione(Donazione $donazione, string $returnUrl, string $cancelUrl): ?string
    {
        return $this->payPalOrderFor($donazione, $returnUrl, $cancelUrl);
    }

    /** Pagina del gateway scelto (stripe, paypal o satispay), null se non si apre. */
    public function checkout(Pagabile $pagabile, string $gateway, string $returnUrl, string $cancelUrl): ?string
    {
        return match ($gateway) {
            'stripe' => $this->stripeCheckoutFor($pagabile, $returnUrl, $cancelUrl),
            'paypal' => $this->payPalOrderFor($pagabile, $returnUrl, $cancelUrl),
            'satispay' => $this->createSatispay($pagabile, $returnUrl),
            default => null,
        };
    }

    protected function stripeCheckoutFor(Pagabile $pagabile, string $returnUrl, string $cancelUrl): ?string
    {
        $config = PaymentGatewaySetting::forTenant($pagabile->getAssociazioneId());

        if ($config === null || ! $config->isStripeOperational()) {
            return null;
        }

        return $this->stripe->createCheckoutSession($config, $pagabile, $returnUrl, $cancelUrl);
    }

    protected function payPalOrderFor(Pagabile $pagabile, string $returnUrl, string $cancelUrl): ?string
    {
        $config = PaymentGatewaySetting::forTenant($pagabile->getAssociazioneId());

        if ($config === null || ! $config->isPayPalOperational()) {
            return null;
        }

        return $this->paypal->createOrder($config, $pagabile, $returnUrl, $cancelUrl);
    }

    public function createSatispay(Pagabile $pagabile, string $returnUrl): ?string
    {
        $config = PaymentGatewaySetting::forTenant($pagabile->getAssociazioneId());

        if ($config === null || ! $config->isSatispayOperational()) {
            return null;
        }

        return app(SatispayGateway::class)->creaPagamento($config, $pagabile, $returnUrl,
            // {uuid} lo sostituisce Satispay: non va codificato
            route('webhooks.satispay', ['associazione' => $pagabile->getAssociazioneId()]).'?payment_id={uuid}');
    }

    // ------------------------------------------------------------------
    // Webhook
    // ------------------------------------------------------------------

    /**
     * Gestisce il webhook Stripe per il tenant indicato.
     * Verifica firma obbligatoria con il webhook secret per-tenant; poi,
     * sull'evento firmato: deduplica per id evento (cache 24h), controllo
     * della modalità live/test rispetto alla chiave configurata (quando
     * ricavabile dal prefisso sk_/rk_), e confronto di stato del pagamento,
     * importo e valuta della sessione con il pagabile prima di accreditare.
     */
    public function handleStripeWebhook(string $payload, string $signatureHeader, string $associazioneId): EsitoWebhook
    {
        $config = PaymentGatewaySetting::forTenant($associazioneId);

        if ($config === null || blank($config->stripe_webhook_secret)) {
            return EsitoWebhook::FALLITO;
        }

        $event = $this->stripe->constructWebhookEvent($payload, $signatureHeader, $config->stripe_webhook_secret);

        if ($event === null) {
            return EsitoWebhook::FALLITO;
        }

        if (! in_array($event['type'] ?? null, ['checkout.session.completed', 'invoice.paid', 'customer.subscription.deleted'], true)) {
            // Eventi diversi: ack senza azione (evita retry inutili da Stripe)
            return EsitoWebhook::OK;
        }

        // Modalità live/test dell'evento coerente con la chiave del tenant
        // (solo quando il prefisso della chiave la rende ricavabile)
        $livemodeAttesa = $config->stripeLivemodeAttesa();

        if ($livemodeAttesa !== null && array_key_exists('livemode', $event)
            && (bool) $event['livemode'] !== $livemodeAttesa) {
            Log::warning('PaymentService: webhook Stripe con livemode incoerente con la chiave configurata', [
                'associazione_id' => $associazioneId,
                'event_id' => $event['id'] ?? null,
                'livemode_evento' => (bool) $event['livemode'],
                'livemode_atteso' => $livemodeAttesa,
            ]);

            return EsitoWebhook::IGNORATO;
        }

        // Deduplica per id evento: Stripe può consegnare lo stesso evento più
        // volte; la chiave va presa SOLO dopo la verifica della firma, così
        // una richiesta non firmata non può "bruciare" l'id di un evento vero
        $chiaveDedup = $this->chiaveDedupStripe($associazioneId, $event);

        if ($chiaveDedup !== null && ! Cache::add($chiaveDedup, true, now()->addHours(self::WEBHOOK_DEDUP_TTL_HOURS))) {
            Log::info('PaymentService: webhook Stripe già elaborato, replay ignorato', [
                'associazione_id' => $associazioneId,
                'event_id' => $event['id'],
            ]);

            return EsitoWebhook::OK;
        }

        try {
            $oggetto = (array) data_get($event, 'data.object', []);
            $esito = $event['type'] !== 'checkout.session.completed' || data_get($oggetto, 'metadata.tipo') === DonazioniRicorrenti::TIPO
                ? app(DonazioniRicorrenti::class)->evento($event['type'], $oggetto, $associazioneId)
                : $this->elaboraSessioneStripe($event, $config, $associazioneId);
        } catch (\Throwable $e) {
            // Eccezione (deadlock, timeout del DB): la chiave non deve restare, altrimenti
            // il retry di Stripe verrebbe scartato come replay e il pagamento non registrato
            if ($chiaveDedup !== null) {
                Cache::forget($chiaveDedup);
            }

            throw $e;
        }

        if ($esito === EsitoWebhook::FALLITO && $chiaveDedup !== null) {
            // Elaborazione non riuscita: libera la chiave perché il retry di
            // Stripe venga elaborato davvero
            Cache::forget($chiaveDedup);
        }

        return $esito;
    }

    /**
     * Chiave di deduplica dell'evento Stripe (null se l'evento non porta un id).
     *
     * @param  array<string, mixed>  $event
     */
    protected function chiaveDedupStripe(string $associazioneId, array $event): ?string
    {
        $eventId = $event['id'] ?? null;

        if (! is_string($eventId) || $eventId === '') {
            return null;
        }

        return 'webhook-stripe:'.$associazioneId.':'.$eventId;
    }

    /**
     * Elabora una checkout.session.completed già verificata e deduplicata.
     *
     * @param  array<string, mixed>  $event
     */
    protected function elaboraSessioneStripe(array $event, PaymentGatewaySetting $config, string $associazioneId): EsitoWebhook
    {
        $session = (array) data_get($event, 'data.object', []);
        $transactionId = (string) (data_get($session, 'payment_intent') ?: data_get($session, 'id', ''));

        // Dispatch per tipo: default 'quota' per retrocompatibilità
        // con le sessioni checkout legacy in volo (senza metadata.tipo)
        $tipo = (string) (data_get($session, 'metadata.tipo') ?: Pagabile::TIPO_QUOTA);

        $pagabileId = $tipo === Pagabile::TIPO_QUOTA
            ? (data_get($session, 'metadata.quota_id') ?: data_get($session, 'metadata.pagabile_id'))
            : data_get($session, 'metadata.pagabile_id');

        if (blank($pagabileId)) {
            Log::warning('PaymentService: webhook Stripe senza id del pagabile nei metadata', ['tipo' => $tipo]);

            return EsitoWebhook::FALLITO;
        }

        $pagabileId = (string) $pagabileId;

        // Stato, importo e valuta della sessione devono corrispondere al
        // pagabile: altrimenti nessun accredito (ack "ignorato", un retry
        // non cambierebbe nulla)
        $pagabile = $this->trovaPagabile($tipo, $pagabileId, $associazioneId);

        if ($pagabile !== null && ! $this->sessioneStripeCoerente($session, $pagabile, $config, $event['id'] ?? null)) {
            return EsitoWebhook::IGNORATO;
        }

        $pagatore = data_get($session, 'metadata.pagato_da');
        $pagatore = is_string($pagatore) ? $this->accountPagatore($pagatore, $associazioneId) : null;

        $ok = match ($tipo) {
            Pagabile::TIPO_PRENOTAZIONE => $this->onPagamentoPrenotazioneCompletato($pagabileId, $associazioneId, 'stripe', $transactionId, $pagatore),
            Pagabile::TIPO_DONAZIONE => $this->onPagamentoDonazioneCompletato($pagabileId, $associazioneId, 'stripe', $transactionId),
            Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE => $this->onPagamentoParzialeCompletato($pagabileId, $associazioneId, 'stripe', $transactionId, $pagatore),
            Pagabile::TIPO_CUMULATIVO => $this->onPagamentoCumulativoCompletato($pagabileId, $associazioneId, 'stripe', $transactionId, is_numeric(data_get($session, 'amount_total')) ? ((int) data_get($session, 'amount_total')) / 100 : null, $pagatore),
            default => $this->onPaymentCompleted($pagabileId, $associazioneId, 'stripe', $transactionId, is_numeric(data_get($session, 'amount_total')) ? ((int) data_get($session, 'amount_total')) / 100 : null, $pagatore),
        };

        return $ok ? EsitoWebhook::OK : EsitoWebhook::FALLITO;
    }

    /**
     * Confronta payment_status, amount_total e currency della Checkout
     * Session con il pagabile e la valuta del tenant. I campi assenti
     * (mai in un evento reale di Stripe) vengono saltati con un warning.
     *
     * @param  array<string, mixed>  $session
     */
    protected function sessioneStripeCoerente(array $session, Pagabile $pagabile, PaymentGatewaySetting $config, mixed $eventId): bool
    {
        $contesto = [
            'event_id' => $eventId,
            'tipo' => $pagabile->getPagabileTipo(),
            'pagabile_id' => $pagabile->getPagabileId(),
        ];

        if (array_key_exists('payment_status', $session) && $session['payment_status'] !== 'paid') {
            Log::warning('PaymentService: sessione Stripe completata ma non pagata, nessun accredito', $contesto + [
                'payment_status' => $session['payment_status'],
            ]);

            return false;
        }

        if (array_key_exists('amount_total', $session)) {
            $atteso = (int) round($pagabile->getImporto() * 100);

            if ((int) $session['amount_total'] !== $atteso) {
                Log::warning('PaymentService: importo Stripe diverso da quello del pagabile, nessun accredito', $contesto + [
                    'amount_total' => $session['amount_total'],
                    'atteso' => $atteso,
                ]);

                return false;
            }
        } else {
            Log::warning('PaymentService: amount_total assente nella sessione Stripe, confronto importo saltato', $contesto);
        }

        if (array_key_exists('currency', $session)) {
            $attesa = strtolower($config->valuta ?: 'eur');

            if (strtolower((string) $session['currency']) !== $attesa) {
                Log::warning('PaymentService: valuta Stripe diversa da quella del tenant, nessun accredito', $contesto + [
                    'currency' => $session['currency'],
                    'attesa' => $attesa,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * Notifica di Satispay: stato, importo e pagabile si leggono dall'API.
     */
    public function handleSatispay(string $associazioneId, string $pagamentoId): EsitoWebhook
    {
        $config = PaymentGatewaySetting::forTenant($associazioneId);

        if ($config === null || ! $config->haChiaviSatispay()) {
            return EsitoWebhook::FALLITO;
        }

        $pagamento = app(SatispayGateway::class)->pagamento($config, $pagamentoId);
        if ($pagamento === null) {
            return EsitoWebhook::FALLITO;
        }
        if (($pagamento['status'] ?? null) !== 'ACCEPTED' || ($pagamento['id'] ?? null) !== $pagamentoId) {
            // In attesa o annullato: nulla da registrare
            if (($pagamento['status'] ?? null) === 'CANCELED') {
                $this->chiudiSatispay($associazioneId, $pagamentoId);
            }

            return EsitoWebhook::IGNORATO;
        }

        $tipo = (string) data_get($pagamento, 'metadata.tipo');
        $pagabileId = (string) data_get($pagamento, 'metadata.pagabile_id');
        if ($pagabileId === '') {
            // Pagamento fatto con Satispay fuori dal gestionale
            return EsitoWebhook::IGNORATO;
        }

        $importo = (int) ($pagamento['amount_unit'] ?? 0);
        $pagabile = $this->trovaPagabile($tipo, $pagabileId, $associazioneId);
        if ($pagabile !== null && ($importo !== (int) round($pagabile->getImporto() * 100) || ($pagamento['currency'] ?? 'EUR') !== 'EUR')) {
            Log::warning('PaymentService: importo Satispay diverso da quello del pagabile, nessun accredito', [
                'tipo' => $tipo,
                'pagabile_id' => $pagabileId,
                'amount_unit' => $importo,
            ]);
            $this->chiudiSatispay($associazioneId, $pagamentoId);

            return EsitoWebhook::IGNORATO;
        }

        $pagatore = data_get($pagamento, 'metadata.pagato_da');
        $pagatore = is_string($pagatore) ? $this->accountPagatore($pagatore, $associazioneId) : null;

        $ok = match ($tipo) {
            Pagabile::TIPO_PRENOTAZIONE => $this->onPagamentoPrenotazioneCompletato($pagabileId, $associazioneId, 'satispay', $pagamentoId, $pagatore),
            Pagabile::TIPO_DONAZIONE => $this->onPagamentoDonazioneCompletato($pagabileId, $associazioneId, 'satispay', $pagamentoId),
            Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE => $this->onPagamentoParzialeCompletato($pagabileId, $associazioneId, 'satispay', $pagamentoId, $pagatore),
            Pagabile::TIPO_CUMULATIVO => $this->onPagamentoCumulativoCompletato($pagabileId, $associazioneId, 'satispay', $pagamentoId, $importo / 100, $pagatore),
            default => $this->onPaymentCompleted($pagabileId, $associazioneId, 'satispay', $pagamentoId, $importo / 100, $pagatore),
        };

        if (! $ok) {
            return EsitoWebhook::FALLITO;
        }
        $this->chiudiSatispay($associazioneId, $pagamentoId);

        return EsitoWebhook::OK;
    }

    private function chiudiSatispay(string $associazioneId, string $pagamentoId): void
    {
        PagamentoSatispay::allTenants()->where('associazione_id', $associazioneId)->where('pagamento_id', $pagamentoId)
            ->whereNull('chiuso_il')->update(['chiuso_il' => now()]);
    }

    /**
     * Gestisce il webhook PayPal per il tenant indicato: verifica firma
     * obbligatoria (paypal_webhook_id richiesto) + CAPTURE dell'ordine
     * approvato. La fonte di verità per custom_id e importo è SOLO la
     * risposta del capture (o i dettagli dell'ordine letti via API se il
     * capture non riporta il custom_id), mai l'evento ricevuto.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, string|null>  $headers
     */
    public function handlePayPalWebhook(array $event, array $headers, string $associazioneId): EsitoWebhook
    {
        $config = PaymentGatewaySetting::forTenant($associazioneId);

        if ($config === null || ! $config->isPayPalOperational()) {
            return EsitoWebhook::FALLITO;
        }

        // Fix sicurezza rispetto al legacy: verifica firma ufficiale
        if (! $this->paypal->verifyWebhookSignature($config, $headers, $event)) {
            Log::warning('PaymentService: firma webhook PayPal non valida', ['associazione_id' => $associazioneId]);

            return EsitoWebhook::FALLITO;
        }

        if (($event['event_type'] ?? null) !== 'CHECKOUT.ORDER.APPROVED') {
            // Altri eventi: ack senza azione
            return EsitoWebhook::OK;
        }

        $orderId = data_get($event, 'resource.id');

        if (blank($orderId)) {
            return EsitoWebhook::FALLITO;
        }

        $orderId = (string) $orderId;

        // È il webhook a completare l'incasso (capture server-side)
        $capture = $this->paypal->captureOrder($config, $orderId);

        if (! isset($capture['status'])) {
            // Un ordine già incassato non si incassa di nuovo: se la notifica
            // precedente si è interrotta a metà, lo stato è nei suoi dettagli
            $capture = $this->paypal->showOrderDetails($config, $orderId);
        }

        if ($capture === null || ($capture['status'] ?? null) !== 'COMPLETED') {
            Log::warning('PaymentService: capture PayPal non completato', ['order_id' => $orderId]);

            return EsitoWebhook::FALLITO;
        }

        $customId = data_get($capture, 'purchase_units.0.payments.captures.0.custom_id')
            ?: data_get($capture, 'purchase_units.0.custom_id');

        if (blank($customId)) {
            // Il capture non riporta il custom_id: lo si legge dall'ordine via
            // API, mai dall'evento (che non è una fonte affidabile)
            $dettagli = $this->paypal->showOrderDetails($config, $orderId);

            $customId = data_get($dettagli, 'purchase_units.0.custom_id')
                ?: data_get($dettagli, 'purchase_units.0.payments.captures.0.custom_id');
        }

        if (blank($customId)) {
            Log::warning('PaymentService: custom_id assente nel capture e nei dettagli ordine PayPal', ['order_id' => $orderId]);

            return EsitoWebhook::FALLITO;
        }

        $captureId = data_get($capture, 'purchase_units.0.payments.captures.0.id');
        $transactionId = (string) ($captureId ?: $orderId);

        // custom_id "prenotazione:{uuid}" / "donazione:{uuid}" → tipo esplicito;
        // UUID nudo → quota (retrocompatibilità con gli ordini legacy in volo)
        [$entita, $pagatoreId] = CustomIdPayPal::separa((string) $customId);
        [$tipo, $pagabileId] = $this->parseCustomId($entita);

        // Importo e valuta catturati devono corrispondere al pagabile:
        // altrimenti nessun accredito (ack "ignorato" a PayPal)
        $pagabile = $this->trovaPagabile($tipo, $pagabileId, $associazioneId);

        if ($pagabile !== null && ! $this->captureCoerente($capture, $pagabile, $config, $orderId)) {
            return EsitoWebhook::IGNORATO;
        }

        $pagatore = $pagatoreId !== null ? $this->accountPagatore($pagatoreId, $associazioneId) : null;
        $catturato = data_get($capture, 'purchase_units.0.payments.captures.0.amount.value');
        $catturato = is_numeric($catturato) ? (float) $catturato : null;

        $ok = match ($tipo) {
            Pagabile::TIPO_PRENOTAZIONE => $this->onPagamentoPrenotazioneCompletato($pagabileId, $associazioneId, 'paypal', $transactionId, $pagatore),
            Pagabile::TIPO_DONAZIONE => $this->onPagamentoDonazioneCompletato($pagabileId, $associazioneId, 'paypal', $transactionId),
            Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE => $this->onPagamentoParzialeCompletato($pagabileId, $associazioneId, 'paypal', $transactionId, $pagatore),
            Pagabile::TIPO_CUMULATIVO => $this->onPagamentoCumulativoCompletato($pagabileId, $associazioneId, 'paypal', $transactionId, $catturato, $pagatore),
            default => $this->onPaymentCompleted($pagabileId, $associazioneId, 'paypal', $transactionId, $catturato, $pagatore),
        };

        return $ok ? EsitoWebhook::OK : EsitoWebhook::FALLITO;
    }

    /**
     * Confronta importo e valuta del capture PayPal con il pagabile e la
     * valuta del tenant. Un capture senza importo (mai in una risposta
     * reale dell'API) viene accettato con un warning.
     *
     * @param  array<string, mixed>  $capture
     */
    protected function captureCoerente(array $capture, Pagabile $pagabile, PaymentGatewaySetting $config, string $orderId): bool
    {
        $contesto = [
            'order_id' => $orderId,
            'tipo' => $pagabile->getPagabileTipo(),
            'pagabile_id' => $pagabile->getPagabileId(),
        ];

        $amount = data_get($capture, 'purchase_units.0.payments.captures.0.amount');

        if (! is_array($amount) || ! array_key_exists('value', $amount)) {
            Log::warning('PaymentService: importo assente nel capture PayPal, confronto importo saltato', $contesto);

            return true;
        }

        $catturato = round((float) $amount['value'], 2);
        $atteso = round($pagabile->getImporto(), 2);

        if (abs($catturato - $atteso) >= 0.005) {
            Log::warning('PaymentService: importo PayPal diverso da quello del pagabile, nessun accredito', $contesto + [
                'catturato' => $amount['value'],
                'atteso' => number_format($atteso, 2, '.', ''),
            ]);

            return false;
        }

        if (array_key_exists('currency_code', $amount)) {
            $attesa = strtoupper($config->valuta ?: 'EUR');

            if (strtoupper((string) $amount['currency_code']) !== $attesa) {
                Log::warning('PaymentService: valuta PayPal diversa da quella del tenant, nessun accredito', $contesto + [
                    'currency_code' => $amount['currency_code'],
                    'attesa' => $attesa,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * Carica il pagabile del tenant per il confronto importi (null se non
     * esiste: in quel caso decidono i gestori post-pagamento, che ack-ano).
     */
    protected function trovaPagabile(string $tipo, string $pagabileId, string $associazioneId): ?Pagabile
    {
        $query = match ($tipo) {
            Pagabile::TIPO_PRENOTAZIONE => Prenotazione::allTenants(),
            Pagabile::TIPO_DONAZIONE => Donazione::allTenants(),
            Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE => PagamentoPrenotazione::allTenants(),
            Pagabile::TIPO_CUMULATIVO => PagamentoCumulativo::allTenants(),
            default => Quota::allTenants(),
        };

        /** @var Pagabile|null $pagabile */
        $pagabile = $query->where('associazione_id', $associazioneId)->find($pagabileId);

        return $pagabile;
    }

    /**
     * Scompone il custom_id PayPal in [tipo, id].
     *
     * @return array{0: string, 1: string}
     */
    protected function parseCustomId(string $customId): array
    {
        foreach ([Pagabile::TIPO_PRENOTAZIONE, Pagabile::TIPO_DONAZIONE, Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE, Pagabile::TIPO_CUMULATIVO] as $tipo) {
            $prefisso = $tipo.':';

            if (str_starts_with($customId, $prefisso)) {
                return [$tipo, substr($customId, strlen($prefisso))];
            }
        }

        return [Pagabile::TIPO_QUOTA, $customId];
    }

    /**
     * Account indicato nel checkout, solo se è della stessa associazione
     * (anche se nel frattempo è stato chiuso). Un valore non valido non
     * blocca l'incasso: il pagamento si registra senza pagatore.
     */
    protected function accountPagatore(string $accountId, string $associazioneId): ?Account
    {
        return Account::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazioneId)
            ->whereKey($accountId)
            ->first();
    }

    // ------------------------------------------------------------------
    // Post-pagamento prenotazione
    // ------------------------------------------------------------------

    /**
     * Webhook con tipo=prenotazione: dispatch a
     * PrenotazioneService::onPagamentoCompletato (transizione di stato sotto
     * lock per-evento, idempotente sul replay come per le quote — già pagata
     * → ack senza effetti — e riconferma di una scaduta se c'è ancora posto).
     *
     * Ack SEMPRE al gateway: anche una prenotazione inesistente (null) non
     * va ritentata (parità col flusso quote).
     */
    public function onPagamentoPrenotazioneCompletato(string $prenotazioneId, string $associazioneId, string $gateway, string $transactionId, ?Account $pagatore = null): bool
    {
        $this->prenotazioni->onPagamentoCompletato($prenotazioneId, $associazioneId, $gateway, $transactionId, $pagatore?->id);

        return true;
    }

    /** Acconto o saldo di una prenotazione: ack sempre, come per la prenotazione intera. */
    private function onPagamentoParzialeCompletato(string $pagamentoId, string $associazioneId, string $gateway, string $transactionId, ?Account $pagatore = null): bool
    {
        $this->prenotazioni->onPagamentoParzialeCompletato($pagamentoId, $associazioneId, $gateway, $transactionId, $pagatore?->id);

        return true;
    }

    // ------------------------------------------------------------------
    // Post-pagamento donazione (f.15 piano "Gestione 2")
    // ------------------------------------------------------------------

    /**
     * Webhook con tipo=donazione: dispatch a DonazioneService (modulo
     * economia) — idempotente sul replay come per quote e prenotazioni.
     * Risolto via container per non toccare il costruttore condiviso.
     */
    public function onPagamentoDonazioneCompletato(string $donazioneId, string $associazioneId, string $gateway, string $transactionId): bool
    {
        return app(DonazioneService::class)
            ->onPagamentoCompletato($donazioneId, $associazioneId, $gateway, $transactionId);
    }

    // ------------------------------------------------------------------
    // Post-pagamento unico di più quote
    // ------------------------------------------------------------------

    /**
     * Il denaro di un pagamento unico è arrivato. Prima si segna la
     * transazione, poi ogni riga paga la sua quota in una transazione propria:
     * se una si interrompe il webhook torna e riprende da quella, perché le
     * righe già trattate hanno il loro esito.
     */
    public function onPagamentoCumulativoCompletato(string $id, string $associazioneId, string $gateway, string $transactionId, ?float $importo = null, ?Account $pagatore = null): bool
    {
        $pagamento = DB::transaction(function () use ($id, $associazioneId, $gateway, $transactionId, $importo): ?PagamentoCumulativo {
            $pagamento = PagamentoCumulativo::allTenants()->where('associazione_id', $associazioneId)->lockForUpdate()->find($id);
            if ($pagamento === null || ($pagamento->incassato_il !== null && $pagamento->gateway_transaction_id !== $transactionId)) {
                $this->pagamentoUnicoDaVerificare($pagamento, $associazioneId, $gateway, $transactionId, $importo);

                return null;
            }
            if ($pagamento->incassato_il === null) {
                $pagamento->update(['gateway' => $gateway, 'gateway_transaction_id' => $transactionId, 'incassato_il' => now()]);
            }

            return $pagamento;
        }, self::TENTATIVI_PAGAMENTO);

        if ($pagamento === null) {
            return true;
        }
        foreach ($pagamento->righe as $riga) {
            $this->onPaymentCompleted((string) $riga->quota_id, $associazioneId, $gateway, $transactionId, (float) $riga->importo, $pagatore, $riga);
        }
        $this->riepilogoPagamentoUnico($pagamento);

        return true;
    }

    /** Pagamento unico già incassato con un'altra transazione, o che non c'è più: tutto da rimborsare. */
    private function pagamentoUnicoDaVerificare(?PagamentoCumulativo $pagamento, string $associazioneId, string $gateway, string $transactionId, ?float $importo): void
    {
        if (! Associazione::query()->whereKey($associazioneId)->exists()) {
            return;
        }
        Log::warning('PaymentService: pagamento unico incassato due volte o non più presente, transazione da rimborsare', [
            'pagamento_id' => $pagamento?->id, 'associazione_id' => $associazioneId, 'gateway' => $gateway, 'transaction_id' => $transactionId,
        ]);
        PagamentoDaVerificare::query()->withoutGlobalScopes()->firstOrCreate(['gateway' => $gateway, 'transaction_id' => $transactionId], [
            'associazione_id' => $associazioneId,
            'socio_id' => $pagamento->socio_id ?? $pagamento?->account?->socio_id,
            'importo' => $importo ?? $pagamento?->importo,
            'ricevuto_il' => now(),
            'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
            'nota' => PagamentoDaVerificare::DI_PAGAMENTO_UNICO.($pagamento !== null
                ? " {$pagamento->codice} arrivato due volte: questo è il secondo incasso, da rimborsare per intero."
                : ' che nel gestionale non c\'è più: da verificare per il rimborso.'),
        ]);
    }

    /**
     * Perché questa parte di un pagamento unico non può pagare la sua quota,
     * null se può. Da chiamare con la quota bloccata.
     */
    public static function parteNonAccreditabile(?Quota $quota, PagamentoCumulativoRiga $riga): ?string
    {
        return match (true) {
            $quota === null => 'la quota è stata annullata o eliminata dopo l\'avvio del pagamento',
            $quota->isPagata() || filled($quota->gateway_transaction_id) => 'la quota risulta già pagata',
            (int) round((float) $quota->importo * 100) !== $riga->centesimi() => 'l\'importo della quota è cambiato dopo l\'avvio del pagamento, la quota resta da pagare',
            default => null,
        };
    }

    /**
     * Parte di un pagamento unico che non ha pagato la sua quota. Una
     * transazione può avere più parti così: il numero della riga in fondo le
     * distingue, perché transazione e gateway sono unici.
     */
    public function parteDaVerificare(PagamentoCumulativoRiga $riga, string $gateway, ?string $transactionId, string $motivo, ?string $ricevutoIl = null, ?string $utenteId = null): void
    {
        $codice = PagamentoCumulativo::allTenants()->whereKey($riga->pagamento_cumulativo_id)->value('codice');
        PagamentoDaVerificare::query()->withoutGlobalScopes()->create([
            'associazione_id' => $riga->associazione_id,
            'quota_id' => $riga->quota_id,
            'socio_id' => $riga->socio_id,
            'gateway' => $gateway,
            'transaction_id' => $transactionId === null ? null : "{$transactionId}#{$riga->posizione}",
            'importo' => $riga->importo,
            'ricevuto_il' => $ricevutoIl !== null ? Carbon::parse($ricevutoIl)->startOfDay() : now(),
            'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
            'nota' => PagamentoDaVerificare::DI_PAGAMENTO_UNICO." {$codice}, parte per «{$riga->descrizione}»: {$motivo}.",
            'registrato_da' => $utenteId,
        ]);
        $riga->update(['esito' => PagamentoCumulativoRiga::DA_VERIFICARE]);

        $socio = Socio::allTenants()->withTrashed()->find($riga->socio_id);
        if ($socio !== null) {
            $this->logSocioActivity($socio, 'Pagamento doppio da verificare', "Pagamento unico {$codice}, «{$riga->descrizione}»: {$motivo}.");
        }
    }

    /** Un solo riepilogo a chi ha pagato, oltre alle conferme di ogni quota. */
    public function riepilogoPagamentoUnico(PagamentoCumulativo $pagamento): void
    {
        $primo = PagamentoCumulativo::allTenants()->whereKey($pagamento->id)->whereNull('riepilogo_il')->update(['riepilogo_il' => now()]);
        $chi = $pagamento->account ?? $pagamento->socio;
        if ($primo === 1 && $chi !== null) {
            $this->notifyBestEffort($chi, new RiepilogoPagamentoUnicoNotification($pagamento));
        }
    }

    // ------------------------------------------------------------------
    // Post-pagamento comune
    // ------------------------------------------------------------------

    /**
     * Secondo incasso online su una quota già pagata (issue #62). Idempotente:
     * il vincolo unico gateway + transaction_id evita il doppio record sul
     * replay dello stesso webhook; l'attività del socio si scrive solo alla
     * prima ricezione.
     */
    protected function registraPagamentoDoppioOnline(Quota $quota, string $gateway, string $transactionId, ?float $importo): void
    {
        $record = PagamentoDaVerificare::query()->withoutGlobalScopes()->firstOrCreate(
            ['gateway' => $gateway, 'transaction_id' => $transactionId],
            [
                'associazione_id' => $quota->associazione_id,
                'quota_id' => $quota->id,
                'socio_id' => $quota->socio_id,
                'importo' => $importo ?? $quota->importo,
                'ricevuto_il' => now(),
                'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
            ]
        );

        if (! $record->wasRecentlyCreated) {
            return;
        }

        $socio = Socio::allTenants()->withTrashed()->find($quota->socio_id);
        if ($socio !== null) {
            $this->logSocioActivity(
                $socio,
                'Pagamento doppio da verificare',
                sprintf('Pagamento online (%s, transazione %s) arrivato sulla quota %s già pagata: da verificare per il rimborso.', $gateway, $transactionId, $quota->annoScritto())
            );
        }
    }

    /**
     * Pagamento online arrivato per una quota annullata, che resta collegata
     * con il suo socio, o eliminata, senza socio né quota: in evidenza tra i
     * pagamenti da verificare.
     */
    protected function registraPagamentoSenzaQuota(string $quotaId, string $associazioneId, string $gateway, string $transactionId, ?float $importo): void
    {
        Log::warning('PaymentService: pagamento online per una quota annullata o eliminata, transazione da rimborsare', [
            'quota_id' => $quotaId,
            'associazione_id' => $associazioneId,
            'gateway' => $gateway,
            'transaction_id' => $transactionId,
        ]);

        if (! Associazione::query()->whereKey($associazioneId)->exists()) {
            return;
        }

        // Bloccante, come le altre letture prima di uno scritto: vede l'annullo appena fatto
        $annullata = Quota::allTenants()->conAnnullate()->where('associazione_id', $associazioneId)->lockForUpdate()->find($quotaId);

        PagamentoDaVerificare::query()->withoutGlobalScopes()->firstOrCreate(
            ['gateway' => $gateway, 'transaction_id' => $transactionId],
            [
                'associazione_id' => $associazioneId,
                'quota_id' => $annullata?->id,
                'socio_id' => $annullata?->socio_id,
                'importo' => $importo,
                'ricevuto_il' => now(),
                'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
                'nota' => $annullata !== null
                    ? PagamentoDaVerificare::SU_ANNULLATA.' la quota non risulta pagata. Rimborsalo, oppure ripristina la quota e registra il pagamento.'
                    : "Pagamento online arrivato per una quota che non esiste più (eliminata dopo l'apertura del pagamento, rif. {$quotaId}): da verificare per il rimborso.",
            ]
        );
    }

    /**
     * Aggiorna la quota come pagata, logga, auto-attiva il socio (+ tessera)
     * e invia le notifiche. Idempotente: un webhook duplicato viene ack-ato
     * senza ripetere effetti collaterali.
     *
     * La transazione si ritenta da capo su deadlock (1213) e, su MariaDB con
     * innodb_snapshot_isolation, su riga cambiata dopo lo snapshot (1020,
     * tipicamente il contatore delle tessere aggiornato da un pagamento
     * concorrente): entrambi annullano tutta la transazione, e dentro ci sono
     * solo scritture sul database (le notifiche partono dopo il commit),
     * quindi ripeterla è sicuro. Il contatore delle tessere si blocca prima
     * dello snapshot, quindi il 1020 resta una rete di sicurezza; se anche
     * l'ultimo tentativo fallisce il webhook risponde errore e il gateway lo
     * rimanda.
     *
     * Con $riga il denaro è una parte di un pagamento unico: la quota si paga
     * solo se l'importo è ancora quello fermato all'avvio, e una riga già
     * trattata non si tratta di nuovo.
     */
    public function onPaymentCompleted(string $quotaId, string $associazioneId, string $gateway, string $transactionId, ?float $importoIncassato = null, ?Account $pagatore = null, ?PagamentoCumulativoRiga $riga = null): bool
    {
        $notifiche = [];

        // Anno sociale per l'attivazione (stagione sportiva per le ASD, issue
        // #83), letto prima della transazione: dentro, prima del contatore
        // delle tessere, sono ammesse solo letture bloccanti. Resta in memoria:
        // le descrizioni della quota scritte dentro non lo rileggono
        $annoAttivazione = ModalitaAsdAttiva::annoSociale($associazioneId)->corrente();

        // Anche chi ha pagato, e l'attività da cui nasce la quota, si leggono prima, per lo stesso motivo
        $primaLettura = Quota::allTenants()->where('associazione_id', $associazioneId)->find($quotaId);
        $socioId = $pagatore !== null ? $primaLettura?->socio_id : null;
        $pagante = $pagatore !== null
            ? PaganteOnline::per($pagatore, $socioId !== null ? Socio::allTenants()->withTrashed()->find($socioId) : null)
            : null;

        $ok = DB::transaction(function () use ($quotaId, $associazioneId, $gateway, $transactionId, $importoIncassato, $annoAttivazione, $pagatore, $pagante, $riga, $primaLettura, &$notifiche): bool {
            // Nuovo tentativo dopo un deadlock: si riparte senza le notifiche
            // raccolte da quello annullato
            $notifiche = [];

            AttivitaPagate::blocca($primaLettura);
            /** @var Quota|null $quota */
            $quota = Quota::allTenants()
                ->where('id', $quotaId)
                ->where('associazione_id', $associazioneId)
                ->lockForUpdate()
                ->first();

            if ($riga !== null) {
                $riga = PagamentoCumulativoRiga::allTenants()->lockForUpdate()->findOrFail($riga->id);
                if ($riga->esito !== null) {
                    return true;
                }
                $motivo = self::parteNonAccreditabile($quota, $riga);
                if ($motivo !== null) {
                    $this->parteDaVerificare($riga, $gateway, $transactionId, $motivo);

                    return true;
                }
                $riga->update(['esito' => PagamentoCumulativoRiga::PAGATA]);
            }

            if ($quota === null) {
                // Quota sparita (eliminata, per esempio al ritiro da un corso,
                // mentre il checkout era aperto): il denaro è stato incassato.
                // Ack al gateway, ma l'incasso resta da verificare per il
                // rimborso nella pagina "Da verificare" (idempotente sul replay)
                $this->registraPagamentoSenzaQuota($quotaId, $associazioneId, $gateway, $transactionId, $importoIncassato);

                return true;
            }

            // Idempotenza: già pagata o transazione già registrata → ack senza ripetere
            if ($quota->data_pagamento !== null || filled($quota->gateway_transaction_id)) {
                if ($quota->gateway_transaction_id !== $transactionId) {
                    // Non è il replay dello stesso evento: è un SECONDO incasso
                    // sulla stessa quota (es. due checkout aperti in parallelo o
                    // quota già registrata offline). Nessun accredito doppio, ma
                    // il denaro è stato incassato: warning con la transazione da
                    // rimborsare
                    Log::warning('PaymentService: pagamento online su quota già pagata, transazione da rimborsare', [
                        'quota_id' => $quota->id,
                        'associazione_id' => $associazioneId,
                        'gateway' => $gateway,
                        'transaction_id_duplicato' => $transactionId,
                        'transaction_id_registrato' => $quota->gateway_transaction_id,
                        'metodo_registrato' => $quota->metodo_pagamento,
                        'data_pagamento' => $quota->data_pagamento?->toDateString(),
                    ]);

                    // Issue #62: il doppio incasso resta in evidenza nella
                    // pagina "Da verificare" (idempotente sul replay)
                    $this->registraPagamentoDoppioOnline($quota, $gateway, $transactionId, $importoIncassato);
                }

                return true;
            }

            // Lock sulla riga del socio prima di ogni altra lettura o scrittura
            // (ordine quota → socio → contatore tessere): due pagamenti dello
            // stesso socio si serializzano qui. Preso più avanti, il secondo
            // vedrebbe uno snapshot senza la tessera appena emessa dal primo,
            // oppure andrebbe in deadlock con i lock condivisi delle foreign
            // key presi dal log attività
            /** @var Socio|null $socio */
            $socio = Socio::allTenants()->withTrashed()->lockForUpdate()->find($quota->socio_id);

            $this->bloccaContatoreTessere($quota, $socio, $annoAttivazione);

            $quota->forceFill([
                'stato' => Quota::STATO_PAGATA,
                'data_pagamento' => OraItaliana::oggi()->toDateString(),
                'gateway' => $gateway,
                'gateway_transaction_id' => $transactionId,
                'metodo_pagamento' => $gateway,
                'pagata_da_account_id' => $pagatore?->id,
                'pagante_nome' => $pagante['nome'] ?? null,
                'pagante_codice_fiscale' => $pagante['codice_fiscale'] ?? null,
                // Il link pubblico ha fatto il suo lavoro: resta valido solo per
                // la finestra di grazia (ritorno dal gateway + ricevuta)
                'payment_token_expires' => $this->scadenzaTokenDopoPagamento($quota),
            ])->save();

            if ($socio === null) {
                return true;
            }

            $this->logSocioActivity(
                $socio,
                'Pagamento Online',
                sprintf(
                    'Pagamento quota €%s anno %s via %s, transazione: %s',
                    number_format((float) $quota->importo, 2, ',', '.'),
                    $quota->annoScritto(),
                    $gateway,
                    $transactionId
                )
            );

            $eraGiaAttivo = $socio->stato === Socio::STATO_ATTIVO;

            if ($this->attivaDopoPagamento($socio, $quota, $annoAttivazione, "Socio attivato dopo pagamento online ({$gateway}).")) {
                $notifiche[] = [$socio, new BenvenutoSocioNotification($socio)];
            }

            // Rinnovo self-service (f.1 piano Vita sociale): un socio GIÀ attivo
            // che paga la quota dell'anno ottiene la tessera dell'anno
            // emessa/rinnovata se assente
            if ($eraGiaAttivo) {
                $this->emettiTesseraRinnovoBestEffort($socio, $quota);
            }

            $notifiche[] = [$socio, new PagamentoQuotaNotification($quota->fresh() ?? $quota)];

            return true;
        }, self::TENTATIVI_PAGAMENTO);

        // Notifiche fuori transaction, sempre best-effort (mai bloccanti)
        foreach ($notifiche as [$socio, $notification]) {
            $this->notifyBestEffort($socio, $notification);
        }

        // Ricevuta numerata per anno (f.21): fuori transaction (numerazione
        // in transazione propria), idempotente sul replay del webhook e
        // no-op se la quota non risulta pagata
        $this->emettiRicevutaBestEffort($quotaId);

        // Prima nota (f.13 piano "Gestione 2"): movimento automatico di
        // entrata — idempotente (unique su origine) e best-effort, quindi
        // sicuro anche sul replay del webhook
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quotaId);

        return $ok;
    }

    /**
     * Emette (idempotente) la ricevuta numerata della quota pagata e invia
     * la notifica con PDF SOLO alla prima emissione (f.21). Best-effort:
     * nessun errore di ricevuta deve far fallire il flusso di pagamento.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante
     */
    protected function emettiRicevutaBestEffort(string $quotaId, ?array $pagante = null): void
    {
        try {
            /** @var Quota|null $quota */
            $quota = Quota::allTenants()->find($quotaId);

            if ($quota === null) {
                return;
            }

            $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota, $pagante);

            if ($ricevuta === null || ! $ricevuta->wasRecentlyCreated) {
                // Quota non pagata o ricevuta già emessa in precedenza:
                // nessuna nuova email
                return;
            }

            /** @var Socio|null $socio */
            $socio = Socio::allTenants()->withTrashed()->find($quota->socio_id);

            if ($socio !== null) {
                $this->notifyBestEffort($socio, new RicevutaQuotaNotification($ricevuta));
            }
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PaymentService::emettiRicevutaBestEffort', [
                'quota_id' => $quotaId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Crea la tessera per il socio attivato — idempotente per (associazione, socio, anno).
     * Emissione delegata a TesseraIssuer: numerazione unificata {anno}{NNNN}
     * (contatore sotto lock), etichetta template e QR di verifica firmato.
     */
    public function createTesseraForSocio(Socio $socio, ?int $anno = null): ?Tessera
    {
        // Anno sociale in corso: la stagione sportiva per le ASD (issue #83);
        // onPaymentCompleted passa l'anno del contatore già bloccato
        $anno ??= AnnoSociale::delSocio($socio)->corrente();

        // Esistenza ricontrollata sotto lock del socio; una tessera emessa
        // nel frattempo da un altro flusso vale come "già presente" (issue #21)
        $tessera = app(TesseraIssuer::class)->emettiSeNonPresente($socio, ['anno_validita' => $anno]);

        if ($tessera === null) {
            return null;
        }

        $this->logSocioActivity(
            $socio,
            'Generazione Tessera',
            "Tessera {$tessera->numero_tessera} generata dopo il pagamento."
        );

        return $tessera;
    }

    // ------------------------------------------------------------------
    // Helper per altri flussi (es. iscrizione socio)
    // ------------------------------------------------------------------

    /**
     * Crea una quota per l'anno corrente o per l'anno indicato (helper usato
     * da altri flussi, es. rinnovo anticipato per l'anno successivo).
     * Scadenza: fine dell'anno sociale della quota (31/12 se 'solare', fine
     * della stagione sportiva per le ASD a stagione), oggi+1 anno se 'annuale';
     * oppure quella indicata. Mai prima di oggi: la quota di un anno già
     * finito nascerebbe scaduta (#268).
     */
    public static function createQuotaForSocio(
        Socio $socio,
        float $importo,
        ?string $dataPagamento = null,
        string $tipo = 'Quota Associativa',
        ?int $anno = null,
        ?string $scadenza = null,
    ): Quota {
        $anno ??= AnnoSociale::per(Associazione::find($socio->associazione_id))->corrente();
        $dataScadenza = self::scadenzaQuota($socio, $anno, $scadenza);

        $quota = new Quota([
            'socio_id' => $socio->id,
            'associazione_id' => $socio->associazione_id,
            'anno' => $anno,
            // Una quota già pagata si registra per quanto è stato incassato
            ...($dataPagamento === null ? app(CalcoloQuota::class)->attributi($socio, $importo, $anno) : ['importo' => $importo]),
            'data_scadenza' => $dataScadenza,
            'data_pagamento' => $dataPagamento,
            'stato' => $dataPagamento !== null ? Quota::STATO_PAGATA : Quota::STATO_DA_PAGARE,
            'tipo' => $tipo,
        ]);
        $quota->save();

        return $quota;
    }

    /** Entro quando va pagata una quota: la data indicata o quella dell'associazione, mai prima di oggi. */
    public static function scadenzaQuota(Socio $socio, int $anno, ?string $scadenza = null): string
    {
        /** @var Associazione|null $associazione */
        $associazione = Associazione::find($socio->associazione_id);
        $data = $associazione?->tesseramento()->scadenzaAnnuale() ? OraItaliana::giorno()->addYear() : AnnoSociale::per($associazione)->fine($anno);

        // Scadenza calcolata: se cade in un giorno chiuso per la sede del socio slitta (#35)
        return max(
            $scadenza ?? app(CalendarioAperture::class)->slittaSeChiuso($data, $socio->sede_id, $socio->associazione_id)->toDateString(),
            now('Europe/Rome')->toDateString(),
        );
    }

    // ------------------------------------------------------------------
    // Interni
    // ------------------------------------------------------------------

    /**
     * Scadenza del token di pagamento dopo l'incasso online: la più vicina
     * tra quella attuale e ora + finestra di grazia (null resta null).
     */
    protected function scadenzaTokenDopoPagamento(Quota $quota): ?CarbonInterface
    {
        if (blank($quota->payment_token)) {
            return $quota->payment_token_expires;
        }

        $grazia = now()->addHours(self::TOKEN_GRACE_AFTER_PAYMENT_HOURS);
        $attuale = $quota->payment_token_expires;

        return $attuale !== null && $attuale->lt($grazia) ? $attuale : $grazia;
    }

    /**
     * Log attività socio — append-only, fail-safe (mai bloccante, parità legacy).
     */
    protected function logSocioActivity(Socio $socio, string $tipo, string $descrizione, ?Utente $utente = null): void
    {
        try {
            StoricoAttivitaSocio::create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'utente_id' => $utente?->id,
                'tipo_attivita' => $tipo,
                'descrizione' => $descrizione,
                'data_attivita' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PaymentService::logSocioActivity', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Notifica best-effort: ogni errore è solo loggato,
     * il flusso pagamenti non fallisce mai per colpa delle notifiche.
     */
    protected function notifyBestEffort(Socio|Account $destinatario, object $notification): void
    {
        // Se chi chiama ha una transazione aperta si aspetta il commit: niente
        // conferme per un pagamento annullato, né invii con le righe bloccate
        DB::afterCommit(function () use ($destinatario, $notification): void {
            try {
                $destinatario->notify($notification);
            } catch (\Throwable $e) {
                Log::warning('PaymentService::notifyBestEffort', [
                    'destinatario_id' => $destinatario->id,
                    'notification' => $notification::class,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
