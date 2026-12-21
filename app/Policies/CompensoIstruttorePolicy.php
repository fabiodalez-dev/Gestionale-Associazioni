<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiIstruttori;

/**
 * Permessi del modulo istruttori (modalità ASD/SSD, issue #83, fase 4): vedi PermessiIstruttori.
 */
class CompensoIstruttorePolicy
{
    use PermessiIstruttori;
}
