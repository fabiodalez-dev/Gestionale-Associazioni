<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Rimborsi spese dei volontari, lato gestionale.
 */
class RimborsoSpesePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
