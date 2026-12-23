<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Polizze dei volontari.
 */
class PolizzaVolontariPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'soci';
    }
}
