<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Cinque per mille: permessi della prima nota.
 */
class ContributoCinquePerMillePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
