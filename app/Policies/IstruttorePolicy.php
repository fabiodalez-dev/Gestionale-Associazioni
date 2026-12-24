<?php

namespace App\Policies;

use App\Models\Istruttore;
use App\Models\Utente;
use App\Policies\Concerns\PermessiIstruttori;

/**
 * Permessi del modulo istruttori (modalità ASD/SSD, issue #83, fase 4): vedi PermessiIstruttori.
 */
class IstruttorePolicy
{
    use PermessiIstruttori;

    /** Dati sulla salute: decide solo chi può già leggere le schede dei minori. */
    public function autorizzaSchedeMinori(Utente $utente, Istruttore $istruttore): bool
    {
        return $utente->can('minori.salute') && $this->view($utente, $istruttore);
    }
}
