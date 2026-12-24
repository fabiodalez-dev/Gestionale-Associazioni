<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/** Lotterie, tombole e pesche: come le raccolte fondi. */
class ManifestazioneSortePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }
}
