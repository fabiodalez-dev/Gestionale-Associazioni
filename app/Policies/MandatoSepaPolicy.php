<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Mandati SEPA dei soci: come le quote.
 */
class MandatoSepaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'quote';
    }
}
