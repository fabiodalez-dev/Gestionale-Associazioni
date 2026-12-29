<?php

namespace App\Data\ApiV1;

use Spatie\LaravelData\Data;

class HealthCredenzialeData extends Data
{
    public function __construct(
        /** "chiave" o "token". */
        public string $tipo,
        public string $id,
    ) {}
}
