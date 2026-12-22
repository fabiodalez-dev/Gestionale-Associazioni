<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/**
 * Webhook in uscita.
 */
class WebhookUscitaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'api';
    }
}
