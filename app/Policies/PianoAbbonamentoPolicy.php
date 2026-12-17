<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiCorsi;

/**
 * Permessi del modulo corsi (modalità ASD/SSD, issue #83): vedi PermessiCorsi.
 */
class PianoAbbonamentoPolicy
{
    use PermessiCorsi;
}
