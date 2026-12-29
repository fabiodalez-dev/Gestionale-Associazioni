<?php

namespace App\Data\ApiV1;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Risposta di GET /api/v1/health (issue #75).
 *
 * Senza credenziali contiene solo stato e versioni. Con una credenziale
 * valida aggiunge `associazione` (null per le credenziali globali) e
 * `moduli`; i campi assenti sono omessi, non valorizzati a null.
 */
class HealthData extends Data
{
    public function __construct(
        public bool $success,
        /** "ok" se il database risponde, "error" altrimenti (HTTP 503). */
        public string $status,
        /** Versione del gestionale, letta dal file VERSION. */
        public string $app_version,
        /** Versione della REST API, per esempio "v1". */
        public string $api_version,
        /** Associazione della credenziale; null per le credenziali globali; assente senza credenziale. */
        public HealthAssociazioneData|null|Optional $associazione = new Optional,
        /** Moduli disponibili per la credenziale; assente senza credenziale. */
        public HealthModuliData|Optional $moduli = new Optional,
        /** Chiave o token usato: è lo stesso `credenziale` dei webhook; assente senza credenziale. */
        public HealthCredenzialeData|Optional $credenziale = new Optional,
    ) {}
}
