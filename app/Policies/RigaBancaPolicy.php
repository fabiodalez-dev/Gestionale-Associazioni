<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Estratto conto della banca: come la prima nota.
 */
class RigaBancaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
