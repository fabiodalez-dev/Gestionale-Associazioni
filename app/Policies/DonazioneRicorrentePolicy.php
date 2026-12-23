<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Donazioni ricorrenti: come le donazioni.
 */
class DonazioneRicorrentePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
