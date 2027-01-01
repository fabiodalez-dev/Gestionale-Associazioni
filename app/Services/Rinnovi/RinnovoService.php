<?php

namespace App\Services\Rinnovi;

use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Iscrizioni\AnnoProssimo;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\TermineQuota;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TesseraIssuer;
use App\Support\OraItaliana;

/**
 * Rinnovo tesseramento self-service (f.1 del piano Vita sociale).
 *
 * Un socio è "da rinnovare" per l'anno corrente quando non ha una tessera
 * per l'anno. Il rinnovo crea (se mancante) la quota dell'anno via
 * PaymentService::createQuotaForSocio, genera/riusa il payment_token e
 * porta alla pagina di pagamento pubblica esistente; alla conferma del
 * pagamento la tessera dell'anno viene emessa dall'hook in
 * PaymentService::onPaymentCompleted (esteso per i soci già attivi).
 *
 * Rinnovo anticipato: con la tessera dell'anno già emessa, il rinnovo per
 * l'anno successivo è disponibile quando la tessera corrente è nella
 * finestra dei promemoria di rinnovo (che invitano a rinnovare dall'area
 * soci) oppure quando la segreteria ha già aperto la quota dell'anno dopo.
 */
class RinnovoService
{
    /**
     * Pagamenti per la quota di rinnovo, emissione tessere per i rinnovi già
     * pagati.
     */
    public function __construct(
        private readonly PaymentService $payments,
        private readonly TesseraIssuer $tessere,
    ) {}

    /**
     * Anno sociale in corso del socio: l'anno solare, o la stagione sportiva
     * per le ASD con tesseramento a stagione (issue #83).
     */
    public function annoCorrente(Socio $socio): int
    {
        return AnnoSociale::delSocio($socio)->corrente();
    }

    /**
     * Anno per cui il socio può rinnovare adesso: l'anno corrente se manca la
     * tessera, l'anno successivo nella finestra del rinnovo anticipato,
     * altrimenti l'anno corrente (rinnovo non disponibile, vedi puoRinnovare).
     */
    public function annoRinnovo(Socio $socio): int
    {
        $anno = $this->annoCorrente($socio);

        // Ammesso a fine anno direttamente per il prossimo: quello in corso non lo riguarda (#286)
        if (AnnoProssimo::riguarda($socio, $anno)) {
            return $anno + 1;
        }

        if (! $this->haTesseraAnno($socio, $anno)) {
            return $anno;
        }

        return $this->rinnovoAnticipatoDisponibile($socio, $anno + 1) ? $anno + 1 : $anno;
    }

    /**
     * Il socio può avviare il rinnovo self-service?
     * Solo soci Attivi senza tessera per l'anno di rinnovo.
     */
    public function puoRinnovare(Socio $socio, ?int $anno = null): bool
    {
        $anno ??= $this->annoRinnovo($socio);

        return $socio->isAttivo() && ! $this->haTesseraAnno($socio, $anno) && ! AnnoProssimo::riguarda($socio, $anno);
    }

    public function haTesseraAnno(Socio $socio, int $anno): bool
    {
        return Tessera::allTenants()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('anno_validita', $anno)
            ->exists();
    }

    /**
     * Esiste già una quota pagata del socio per l'anno? In quel caso il
     * rinnovo non chiede un nuovo pagamento ma emette solo la tessera.
     * Conta solo la quota sociale: corsi e carnet (modalità ASD) no.
     */
    public function quotaAnnoPagata(Socio $socio, int $anno): bool
    {
        return Quota::allTenants()
            ->associative()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('anno', $anno)
            ->whereNotNull('data_pagamento')
            ->exists();
    }

    /**
     * Quota per il rinnovo dell'anno indicato (default: annoRinnovo): riusa
     * una quota non pagata esistente, altrimenti la crea con l'importo del
     * tipo socio (fallback costo tessera associazione). Garantisce un
     * payment_token valido.
     *
     * Restituisce null se il rinnovo non è disponibile (socio non attivo
     * o tessera dell'anno già presente) oppure se la quota dell'anno risulta
     * già pagata: in quel caso non si chiede un secondo pagamento e la
     * tessera dell'anno, se manca, viene emessa subito.
     */
    public function quotaPerRinnovo(Socio $socio, ?int $anno = null): ?Quota
    {
        $anno = $anno ?? $this->annoRinnovo($socio);

        if (! $this->puoRinnovare($socio, $anno)) {
            return null;
        }

        if ($this->quotaAnnoPagata($socio, $anno)) {
            try {
                $this->tessere->emettiSeAssente($socio, $anno);
            } catch (\Throwable $e) {
                // Best-effort: la segreteria può sempre emetterla a mano
                report($e);
            }

            return null;
        }

        /** @var Quota|null $quota */
        $quota = Quota::allTenants()
            ->associative()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('anno', $anno)
            ->whereNull('data_pagamento')
            ->orderBy('data_scadenza')
            ->first();

        if ($quota === null) {
            $importo = $this->importoRinnovo($socio);
            $scadenza = $socio->associazione === null ? null : app(TermineQuota::class)->rinnovo($socio->associazione, $anno, $socio->sede_id);
            $quota = PaymentService::createQuotaForSocio($socio, $importo, anno: $anno, scadenza: $scadenza);
        }

        if (! $quota->hasValidPaymentToken()) {
            $this->payments->generatePaymentToken($quota);
            $quota->refresh();
        }

        return $quota;
    }

    /**
     * Importo del rinnovo: costo tessera del tipo socio con fallback
     * sul costo tessera dell'associazione (parità con la scheda socio).
     */
    public function importoRinnovo(Socio $socio): float
    {
        $socio->loadMissing(['tipoSocio', 'associazione']);

        $importo = $socio->tipoSocio->costo_tessera ?? $socio->associazione->costo_tessera ?? null;

        return (float) ($importo ?? 0);
    }

    /**
     * Rinnovo anticipato per $anno (= anno corrente + 1): quota di quell'anno
     * già aperta e non pagata, oppure tessera attiva dell'anno corrente in
     * scadenza entro lo step massimo dei promemoria di rinnovo del tenant.
     */
    private function rinnovoAnticipatoDisponibile(Socio $socio, int $anno): bool
    {
        $quotaAperta = Quota::allTenants()
            ->associative()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('anno', $anno)
            ->whereNull('data_pagamento')
            ->exists();

        if ($quotaAperta) {
            return true;
        }

        // Quota dell'anno già pagata ma tessera mai emessa (emissione
        // best-effort fallita al pagamento): il rinnovo resta disponibile
        // per ritentarla, quotaPerRinnovo la emette senza chiedere un nuovo
        // pagamento. Con la tessera già emessa nulla cambia.
        if ($this->quotaAnnoPagata($socio, $anno) && ! $this->haTesseraAnno($socio, $anno)) {
            return true;
        }

        $steps = $socio->associazione()->first()?->promemoriaRinnovoSteps() ?? [];

        if ($steps === []) {
            return false;
        }

        return Tessera::allTenants()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('anno_validita', $anno - 1)
            ->where('stato', Tessera::STATO_ATTIVA)
            ->whereDate('data_scadenza', '>=', OraItaliana::oggi()->toDateString())
            ->whereDate('data_scadenza', '<=', OraItaliana::oggi()->addDays(max($steps))->toDateString())
            ->exists();
    }
}
