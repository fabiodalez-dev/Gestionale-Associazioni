<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Bandi e contributi.
 */
class BandoPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'progetti';
    }
}
