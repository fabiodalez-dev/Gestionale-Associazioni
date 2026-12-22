<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Raccolte fondi: come la prima nota.
 */
class RaccoltaFondiPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
