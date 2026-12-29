<?php

namespace App\Data\ApiV1;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Moduli disponibili in GET /api/v1/health.
 *
 * - `risorse`: per ogni risorsa di PermessiApi se la credenziale può
 *   leggerla e scriverla;
 * - `flag`: interruttori già esistenti dell'associazione (frontend
 *   pubblico, iscrizioni aperte, rubrica, sincronizzazione Google
 *   Calendar). Omesso per le credenziali globali, che non hanno tenant.
 */
class HealthModuliData extends Data
{
    /** @param  array<string, array{read: bool, write: bool}>  $risorse */
    public function __construct(
        public array $risorse,
        public HealthFlagData|Optional $flag = new Optional,
    ) {}
}
