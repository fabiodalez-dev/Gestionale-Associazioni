<?php

namespace App\Data\ApiV1;

use App\Services\ApiV1\ApiClientContext;
use Spatie\LaravelData\Data;

/**
 * Accesso della credenziale a una risorsa API in GET /api/v1/health.
 */
class HealthRisorsaData extends Data
{
    public function __construct(
        public bool $read,
        public bool $write,
    ) {}

    public static function perRisorsa(ApiClientContext $client, string $risorsa): self
    {
        return new self(
            read: $client->hasPermesso($risorsa.':read'),
            write: $client->hasPermesso($risorsa.':write'),
        );
    }
}
