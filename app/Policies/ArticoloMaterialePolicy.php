<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Materiale e divise.
 */
class ArticoloMaterialePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'soci';
    }
}
