<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Protocollo della corrispondenza.
 */
class RegistrazioneProtocolloPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'verbali';
    }
}
