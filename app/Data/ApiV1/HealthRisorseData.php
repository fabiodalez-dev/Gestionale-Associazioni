<?php

namespace App\Data\ApiV1;

use App\Models\Utente;
use App\Services\ApiV1\ApiClientContext;
use Spatie\LaravelData\Data;

/**
 * Accesso della credenziale alle risorse API in GET /api/v1/health,
 * secondo ApiClientContext::hasPermesso() e, per i token Sanctum, i
 * permessi del proprietario.
 */
class HealthRisorseData extends Data
{
    public function __construct(
        public HealthRisorsaData $soci,
        public HealthRisorsaData $tessere,
        public HealthRisorsaData $quote,
        public HealthRisorsaData $eventi,
    ) {}

    public static function fromClient(ApiClientContext $client, ?Utente $proprietario = null): self
    {
        return new self(
            soci: HealthRisorsaData::perRisorsa($client, 'soci', $proprietario),
            tessere: HealthRisorsaData::perRisorsa($client, 'tessere', $proprietario),
            quote: HealthRisorsaData::perRisorsa($client, 'quote', $proprietario),
            eventi: HealthRisorsaData::perRisorsa($client, 'eventi', $proprietario),
        );
    }
}
