<?php

namespace App\Data\ApiV1;

use App\Models\Associazione;
use Spatie\LaravelData\Data;

/**
 * Associazione della credenziale in GET /api/v1/health.
 */
class HealthAssociazioneData extends Data
{
    public function __construct(
        public string $id,
        public ?string $nome,
    ) {}

    public static function fromAssociazione(Associazione $associazione): self
    {
        return new self(
            id: (string) $associazione->id,
            nome: $associazione->nome,
        );
    }
}
