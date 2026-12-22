<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Fatture dei fornitori: permessi della prima nota.
 */
class FatturaRicevutaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
