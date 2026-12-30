<?php

namespace App\Services\Accesso;

/** L'account è vero, ma il servizio non lo dichiara tra quelli ammessi (dominio o gruppo). */
class AccessoEsternoNonAmmesso extends AccessoEsternoNegato
{
    public function __construct(string $messaggio, public readonly string $sub, public readonly string $email)
    {
        parent::__construct($messaggio);
    }
}
