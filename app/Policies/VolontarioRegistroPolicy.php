<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Registro dei volontari: contiene codici fiscali e residenze, come il libro soci.
 */
class VolontarioRegistroPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'soci';
    }
}
