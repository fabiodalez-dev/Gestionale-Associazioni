<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Materiale consegnato ai soci.
 */
class ConsegnaMaterialePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'soci';
    }
}
