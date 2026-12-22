<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Distinte di addebito SEPA: come le quote.
 */
class DistintaSepaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'quote';
    }
}
