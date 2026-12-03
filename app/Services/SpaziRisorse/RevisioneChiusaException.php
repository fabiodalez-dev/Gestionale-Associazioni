<?php

namespace App\Services\SpaziRisorse;

use RuntimeException;

/**
 * Operazione su una revisione inventariale già chiusa (issue #64): letture,
 * importazioni e una seconda chiusura sono rifiutate.
 */
class RevisioneChiusaException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La revisione è chiusa: non accetta più letture.');
    }
}
