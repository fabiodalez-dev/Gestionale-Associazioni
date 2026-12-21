<?php

namespace App\Data\ApiV1;

use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Models\Utente;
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

    /**
     * Con un token Sanctum ($proprietario valorizzato) l'accesso è
     * l'intersezione tra abilities del token e permessi del proprietario,
     * come negli endpoint veri (AuthenticateApiV1): /health non promette
     * accessi che l'API poi nega.
     */
    public static function perRisorsa(ApiClientContext $client, string $risorsa, ?Utente $proprietario = null): self
    {
        $concesso = fn (string $permesso): bool => $client->hasPermesso($permesso)
            && ($proprietario === null || AuthenticateApiV1::proprietarioHaPermesso($proprietario, $permesso));

        return new self(
            read: $concesso($risorsa.':read'),
            write: $concesso($risorsa.':write'),
        );
    }
}
