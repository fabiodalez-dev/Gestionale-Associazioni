<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Convenzioni per i soci.
 */
class ConvenzionePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'comunicazione';
    }
}
