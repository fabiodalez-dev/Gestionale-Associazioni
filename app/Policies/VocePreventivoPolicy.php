<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Bilancio preventivo: come la prima nota.
 */
class VocePreventivoPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
