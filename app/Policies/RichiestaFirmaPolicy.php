<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Documenti da firmare.
 */
class RichiestaFirmaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'documenti';
    }
}
