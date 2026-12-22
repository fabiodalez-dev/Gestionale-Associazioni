<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Fatture emesse: permessi della prima nota.
 */
class FatturaEmessaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
