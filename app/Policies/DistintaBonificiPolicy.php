<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Distinte di bonifici in uscita: come la prima nota.
 */
class DistintaBonificiPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
