<?php

namespace App\Policies;

use App\Models\ResponsabileSafeguarding;
use App\Models\SegnalazioneSafeguarding;
use App\Models\Utente;

/**
 * Le segnalazioni le legge solo il responsabile in carica: né amministratori
 * né super admin, perché potrebbero riguardare loro.
 */
class SegnalazioneSafeguardingPolicy
{
    public function viewAny(Utente $utente): bool
    {
        return $utente->associazione_id !== null
            && ResponsabileSafeguarding::inCarica($utente->associazione_id)?->utente_id === $utente->id;
    }

    public function update(Utente $utente, SegnalazioneSafeguarding $segnalazione): bool
    {
        return $this->viewAny($utente) && $segnalazione->associazione_id === $utente->associazione_id;
    }
}
