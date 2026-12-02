<?php

namespace App\Data\ApiV1;

use App\Services\ApiV1\ApiClientContext;
use Spatie\LaravelData\Data;

/**
 * Accesso della credenziale alle risorse API in GET /api/v1/health,
 * secondo ApiClientContext::hasPermesso().
 */
class HealthRisorseData extends Data
{
    public function __construct(
        public HealthRisorsaData $soci,
        public HealthRisorsaData $tessere,
        public HealthRisorsaData $quote,
        public HealthRisorsaData $eventi,
    ) {}

    public static function fromClient(ApiClientContext $client): self
    {
        return new self(
            soci: HealthRisorsaData::perRisorsa($client, 'soci'),
            tessere: HealthRisorsaData::perRisorsa($client, 'tessere'),
            quote: HealthRisorsaData::perRisorsa($client, 'quote'),
            eventi: HealthRisorsaData::perRisorsa($client, 'eventi'),
        );
    }
}
