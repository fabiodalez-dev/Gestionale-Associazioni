<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/** Testi di delibera: permessi delle riunioni, per chi vede tutte le sedi. */
class ModelloDeliberaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'riunioni';
    }
}
