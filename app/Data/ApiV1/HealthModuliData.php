<?php

namespace App\Data\ApiV1;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Moduli disponibili in GET /api/v1/health.
 *
 * - `risorse`: per ogni risorsa API (soci, tessere, quote, eventi) se la
 *   credenziale può leggerla e scriverla (ApiClientContext::hasPermesso);
 * - `flag`: interruttori già esistenti dell'associazione (frontend
 *   pubblico, iscrizioni aperte, rubrica, sincronizzazione Google
 *   Calendar). Omesso per le credenziali globali, che non hanno tenant.
 */
class HealthModuliData extends Data
{
    public function __construct(
        public HealthRisorseData $risorse,
        public HealthFlagData|Optional $flag = new Optional,
    ) {}
}
