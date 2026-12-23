<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Pratiche dei registri nazionali.
 */
class PraticaRegistroPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'scadenze';
    }
}
